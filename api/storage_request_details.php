<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

header('Content-Type: application/json');

try {
    $pdo = DB::conn();
    
    $id = (int)($_GET['id'] ?? 0);
    $type = $_GET['type'] ?? '';
    
    if (!$id || !$type) {
        throw new Exception('Missing parameters');
    }
    
    $stmt = $pdo->prepare("SELECT *, 
                          DATE_FORMAT(created_at, '%Y-%m-%d %H:%i') as created_at_formatted,
                          DATE_FORMAT(imported_at, '%Y-%m-%d %H:%i') as imported_at_formatted,
                          DATE_FORMAT(custodian_updated_at, '%Y-%m-%d %H:%i') as custodian_updated_at_formatted
                          FROM storage_requests 
                          WHERE id = ? AND type = ?");
    $stmt->execute([$id, $type]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$request) {
        throw new Exception('Request not found');
    }
    
    echo json_encode([
        'success' => true,
        'data' => $request
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>