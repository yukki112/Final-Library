<?php
// api_custodian.php
// Single endpoint to provide book and ebook data to custodian

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST');
header('Access-Control-Allow-Headers: Content-Type');

// Database configuration
$host = 'localhost';
$dbname = 'libr_libra';
$username = 'libr_libra'; // Change as needed
$password = 'Admin123'; // Change as needed

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]);
    exit;
}

// Handle the request
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    getAssets();
} else if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Also accept POST requests if needed
    getAssets();
} else {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
}

function getAssets() {
    global $pdo;
    
    $response = [
        'timestamp' => date('Y-m-d H:i:s'),
        'total_books' => 0,
        'total_ebooks' => 0,
        'total_assets_value' => 0,
        'books' => [],
        'ebooks' => []
    ];
    
    try {
        // Get physical books with copies information
        $booksQuery = "
            SELECT 
                b.id,
                b.title,
                b.author,
                b.isbn,
                b.category,
                c.name as category_name,
                b.publisher,
                b.year_published,
                b.price,
                b.description,
                b.cover_image,
                b.is_active,
                b.created_at,
                b.updated_at,
                b.total_copies_cache as total_copies,
                b.available_copies_cache as available_copies,
                (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id AND bc.status = 'available') as available_now,
                (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id AND bc.status = 'borrowed') as borrowed_copies,
                (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id AND bc.status IN ('lost', 'damaged')) as lost_damaged_copies,
                (SELECT GROUP_CONCAT(bc.copy_number) FROM book_copies bc WHERE bc.book_id = b.id) as all_copy_numbers,
                (b.price * b.total_copies_cache) as total_book_value
            FROM books b
            LEFT JOIN categories c ON b.category_id = c.id
            WHERE b.is_active = 1
            ORDER BY b.title
        ";
        
        $booksStmt = $pdo->query($booksQuery);
        $books = $booksStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Get ebooks
        $ebooksQuery = "
            SELECT 
                e.id,
                e.title,
                e.author,
                e.isbn,
                ec.name as category_name,
                e.publisher,
                e.year_published,
                e.price,
                e.description,
                e.cover_image,
                e.file_format,
                ROUND(e.file_size / 1024, 2) as file_size_kb,
                e.access_type,
                e.access_duration_days,
                e.view_only,
                e.allow_download,
                e.download_count,
                e.view_count,
                e.is_active,
                e.created_at,
                e.updated_at
            FROM ebooks e
            LEFT JOIN ebook_categories ec ON e.category_id = ec.id
            WHERE e.is_active = 1
            ORDER BY e.title
        ";
        
        $ebooksStmt = $pdo->query($ebooksQuery);
        $ebooks = $ebooksStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Calculate totals
        $totalBooksValue = 0;
        $totalEbooksValue = 0;
        
        foreach ($books as $book) {
            $totalBooksValue += (float)$book['price'] * (int)$book['total_copies'];
        }
        
        foreach ($ebooks as $ebook) {
            $totalEbooksValue += (float)$ebook['price'];
        }
        
        // Prepare response
        $response['books'] = $books;
        $response['ebooks'] = $ebooks;
        $response['total_books'] = count($books);
        $response['total_ebooks'] = count($ebooks);
        $response['total_assets_value'] = $totalBooksValue + $totalEbooksValue;
        $response['total_physical_books_value'] = $totalBooksValue;
        $response['total_ebooks_value'] = $totalEbooksValue;
        
        // Add summary statistics
        $response['summary'] = [
            'total_physical_copies' => array_sum(array_column($books, 'total_copies')),
            'available_physical_copies' => array_sum(array_column($books, 'available_now')),
            'borrowed_physical_copies' => array_sum(array_column($books, 'borrowed_copies')),
            'lost_damaged_copies' => array_sum(array_column($books, 'lost_damaged_copies')),
            'total_ebook_downloads' => array_sum(array_column($ebooks, 'download_count')),
            'total_ebook_views' => array_sum(array_column($ebooks, 'view_count')),
            'average_book_price' => count($books) > 0 ? $totalBooksValue / array_sum(array_column($books, 'total_copies')) : 0,
            'average_ebook_price' => count($ebooks) > 0 ? $totalEbooksValue / count($ebooks) : 0
        ];
        
        // Add category breakdown
        $response['category_breakdown'] = [
            'books' => getCategoryBreakdown($books, 'category_name'),
            'ebooks' => getCategoryBreakdown($ebooks, 'category_name')
        ];
        
        http_response_code(200);
        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        
    } catch(PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Database query failed: ' . $e->getMessage()]);
    }
}

function getCategoryBreakdown($items, $categoryField) {
    $breakdown = [];
    foreach ($items as $item) {
        $category = $item[$categoryField] ?: 'Uncategorized';
        if (!isset($breakdown[$category])) {
            $breakdown[$category] = 0;
        }
        $breakdown[$category]++;
    }
    
    // Convert to array of objects
    $result = [];
    foreach ($breakdown as $category => $count) {
        $result[] = [
            'category' => $category,
            'count' => $count
        ];
    }
    
    return $result;
}