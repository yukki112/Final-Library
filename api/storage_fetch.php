<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

header('Content-Type: application/json');

try {
    $type = $_GET['type'] ?? 'books';
    $search = $_GET['search'] ?? '';
    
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
    
    echo json_encode([
        'success' => true,
        'data' => $data['data'] ?? []
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>