<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

header('Content-Type: application/json');

try {
    $pdo = DB::conn();
    
    $method = $_SERVER['REQUEST_METHOD'];
    
    if ($method === 'GET') {
        // Get all pending requests
        $stmt = $pdo->query("SELECT id, request_id, type, title, author, isbn, 
                                    quantity, reason, created_at 
                             FROM storage_requests 
                             WHERE status = 'pending'
                             ORDER BY created_at DESC");
        $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode([
            'success' => true,
            'data' => $requests
        ]);
        
    } else if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input) {
            throw new Exception('Invalid JSON input');
        }
        
        $requestId = $input['request_id'] ?? 0;
        $status = $input['status'] ?? '';
        $rejectionReason = $input['rejection_reason'] ?? '';
        
        if (!$requestId || !in_array($status, ['approved', 'rejected'])) {
            throw new Exception('Invalid parameters');
        }
        
        // Update request status
        $stmt = $pdo->prepare("UPDATE storage_requests SET 
                              status = ?,
                              custodian_status = ?,
                              custodian_notes = ?,
                              custodian_updated_at = NOW(),
                              updated_at = NOW()
                              WHERE id = ?");
        
        $custodianStatus = $status === 'approved' ? 'processing' : 'rejected';
        $stmt->execute([$status, $custodianStatus, $rejectionReason, $requestId]);
        
        // Log the action
        $stmt = $pdo->prepare("INSERT INTO audit_logs (action, entity, entity_id, details, created_at)
                              VALUES ('custodian_update', 'storage_request', ?, ?, NOW())");
        $stmt->execute([
            $requestId,
            json_encode(['status' => $status, 'reason' => $rejectionReason])
        ]);
        
        echo json_encode([
            'success' => true,
            'message' => "Request #{$requestId} updated to {$status}"
        ]);
    }
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>