<?php
// api/maintenance_report.php - API endpoint for property custodian
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';

// Set headers for JSON response
header('Content-Type: application/json');

// Check if it's a POST request
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Get POST data
$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON data']);
    exit;
}

// Validate required fields
$required = ['report_id', 'item_id', 'issue_description', 'priority'];
foreach ($required as $field) {
    if (!isset($input[$field])) {
        http_response_code(400);
        echo json_encode(['error' => "Missing required field: $field"]);
        exit;
    }
}

try {
    $pdo = DB::conn();
    
    // Get the maintenance report
    $stmt = $pdo->prepare("
        SELECT mr.*, li.item_code, li.item_name, li.location_section, li.location_room
        FROM item_maintenance_reports mr
        JOIN library_items li ON mr.item_id = li.id
        WHERE mr.id = ?
    ");
    $stmt->execute([$input['report_id']]);
    $report = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$report) {
        http_response_code(404);
        echo json_encode(['error' => 'Report not found']);
        exit;
    }
    
    // Get API URL from settings
    $stmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'property_custodian_api_url'");
    $apiUrl = $stmt->fetchColumn();
    
    if (!$apiUrl) {
        // Mock response for testing
        echo json_encode([
            'success' => true,
            'message' => 'Report received (API endpoint not configured)',
            'data' => [
                'report_id' => $report['id'],
                'item_code' => $report['item_code'],
                'item_name' => $report['item_name'],
                'issue_description' => $report['issue_description'],
                'priority' => $report['priority'],
                'reported_at' => $report['report_date'],
                'status' => 'received'
            ]
        ]);
        exit;
    }
    
    // Prepare data for external API
    $apiData = [
        'report_id' => $report['id'],
        'item_code' => $report['item_code'],
        'item_name' => $report['item_name'],
        'issue_type' => $report['issue_type'],
        'issue_description' => $report['issue_description'],
        'priority' => $report['priority'],
        'location_section' => $report['location_section'],
        'location_room' => $report['location_room'],
        'reported_at' => $report['report_date'],
        'reported_by' => $_SESSION['user_id'] ?? null,
        'estimated_completion_date' => $report['estimated_completion_date']
    ];
    
    // Send to external API
    $ch = curl_init($apiUrl);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($apiData));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode >= 200 && $httpCode < 300) {
        // Update report with API sent status
        $stmt = $pdo->prepare("
            UPDATE item_maintenance_reports 
            SET api_endpoint = ?, api_response = ?, api_sent_at = NOW() 
            WHERE id = ?
        ");
        $stmt->execute([$apiUrl, $response, $report['id']]);
        
        echo json_encode([
            'success' => true,
            'message' => 'Report sent to property custodian',
            'api_response' => json_decode($response, true)
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'error' => 'Failed to send to external API',
            'http_code' => $httpCode,
            'response' => $response
        ]);
    }
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Server error: ' . $e->getMessage()]);
}