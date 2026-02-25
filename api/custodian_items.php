<?php
/**
 * API Endpoint for Property Custodian
 * Allows external system to fetch and update item requests
 * No API key required - uses simple security via request ID
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$pdo = DB::conn();

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    
    switch ($method) {
        case 'GET':
            handleGet($pdo);
            break;
            
        case 'POST':
            handlePost($pdo);
            break;
            
        default:
            http_response_code(405);
            echo json_encode(['success' => false, 'error' => 'Method not allowed']);
            break;
    }
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

/**
 * Handle GET requests - Fetch pending/approved requests
 */
function handleGet($pdo) {
    $status = $_GET['status'] ?? 'pending';
    $type = $_GET['type'] ?? 'item';
    
    // Validate status
    if (!in_array($status, ['pending', 'approved', 'all'])) {
        $status = 'pending';
    }
    
    $params = [$type];
    $sql = "SELECT id, request_id, type, remote_id, title, description, quantity, reason, 
                   status, custodian_status, created_at
            FROM storage_requests 
            WHERE type = ?";
    
    if ($status !== 'all') {
        $sql .= " AND status = ?";
        $params[] = $status;
    }
    
    $sql .= " ORDER BY created_at DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format the response
    foreach ($requests as &$req) {
        $req['created_at_formatted'] = date('Y-m-d H:i:s', strtotime($req['created_at']));
        $req['item_details'] = [
            'name' => $req['title'],
            'description' => $req['description'],
            'quantity' => $req['quantity']
        ];
    }
    
    echo json_encode([
        'success' => true,
        'data' => $requests,
        'count' => count($requests)
    ]);
}

/**
 * Handle POST requests - Update request status
 */
function handlePost($pdo) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        $input = $_POST;
    }
    
    // Validate required fields
    $request_id = $input['request_id'] ?? null;
    $status = $input['status'] ?? null;
    $rejection_reason = $input['rejection_reason'] ?? '';
    $custodian_notes = $input['notes'] ?? '';
    
    if (!$request_id || !$status) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing required fields']);
        return;
    }
    
    // Validate status
    if (!in_array($status, ['approved', 'rejected'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid status']);
        return;
    }
    
    // Begin transaction
    $pdo->beginTransaction();
    
    // Get the request
    $stmt = $pdo->prepare("SELECT * FROM storage_requests WHERE request_id = ? AND type = 'item'");
    $stmt->execute([$request_id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$request) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Request not found']);
        return;
    }
    
    if ($request['status'] !== 'pending') {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'error' => 'Request already processed']);
        return;
    }
    
    // Update the request
    $stmt = $pdo->prepare("UPDATE storage_requests SET 
                          status = ?,
                          custodian_status = ?,
                          custodian_notes = ?,
                          custodian_updated_at = NOW(),
                          updated_at = NOW()
                          WHERE request_id = ?");
    
    $custodianStatus = $status === 'approved' ? 'processing' : 'rejected';
    $stmt->execute([$status, $custodianStatus, $custodian_notes, $request_id]);
    
    // If approved, create/update the item in synced_items
    if ($status === 'approved') {
        // Check if item already exists
        $stmt = $pdo->prepare("SELECT id FROM synced_items WHERE remote_id = ?");
        $stmt->execute([$request['remote_id']]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($existing) {
            // Update existing item quantity
            $stmt = $pdo->prepare("UPDATE synced_items SET 
                                  quantity = quantity + ?,
                                  available_quantity = available_quantity + ?,
                                  updated_at = NOW()
                                  WHERE remote_id = ?");
            $stmt->execute([$request['quantity'], $request['quantity'], $request['remote_id']]);
            
        } else {
            // Create new item with basic info (will be updated on next sync)
            $itemCode = 'LIB-ITEM-' . str_pad($request['remote_id'], 5, '0', STR_PAD_LEFT);
            
            $stmt = $pdo->prepare("INSERT INTO synced_items (
                remote_id, item_code, item_name, description, quantity, available_quantity,
                status, condition, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, 'available', 'good', NOW(), NOW())");
            
            $stmt->execute([
                $request['remote_id'],
                $itemCode,
                $request['title'],
                $request['description'],
                $request['quantity'],
                $request['quantity']
            ]);
        }
        
        // Update request with imported ID
        $importedId = $existing['id'] ?? $pdo->lastInsertId();
        $stmt = $pdo->prepare("UPDATE storage_requests SET 
                              imported_at = NOW(),
                              imported_id = ?
                              WHERE request_id = ?");
        $stmt->execute([$importedId, $request_id]);
        
        // Create notification for admins
        $stmt = $pdo->prepare("
            INSERT INTO notifications (role_target, type, message, meta, created_at)
            VALUES ('admin', 'request_approved', ?, ?, NOW())
        ");
        $message = "Item request approved: {$request['title']}";
        $meta = json_encode([
            'request_id' => $request_id,
            'item_id' => $importedId,
            'quantity' => $request['quantity']
        ]);
        $stmt->execute([$message, $meta]);
    }
    
    // Log the action
    $stmt = $pdo->prepare("
        INSERT INTO audit_logs (action, entity, entity_id, details, created_at)
        VALUES ('custodian_update', 'storage_request', ?, ?, NOW())
    ");
    $details = json_encode([
        'request_id' => $request_id,
        'status' => $status,
        'reason' => $rejection_reason
    ]);
    $stmt->execute([$request['id'], $details]);
    
    $pdo->commit();
    
    echo json_encode([
        'success' => true,
        'message' => "Request {$status} successfully",
        'request_id' => $request_id,
        'status' => $status
    ]);
}
?>