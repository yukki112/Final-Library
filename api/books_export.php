<?php
// api/books_export.php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();

// Only staff roles can export
if (!in_array(current_user()['role'], ['admin','librarian','assistant'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$pdo = DB::conn();

// Get filters from query string
$filter_category = $_GET['category'] ?? '';
$filter_search = $_GET['search'] ?? '';
$filter_status = $_GET['status'] ?? '';

// Build query for all books (no pagination)
$query = "SELECT 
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
    b.created_at,
    b.updated_at,
    COUNT(DISTINCT bc.id) as total_copies,
    SUM(CASE WHEN bc.status = 'available' THEN 1 ELSE 0 END) as available_copies,
    SUM(CASE WHEN bc.status = 'borrowed' THEN 1 ELSE 0 END) as borrowed_copies,
    SUM(CASE WHEN bc.status = 'reserved' THEN 1 ELSE 0 END) as reserved_copies,
    SUM(CASE WHEN bc.status = 'lost' THEN 1 ELSE 0 END) as lost_copies,
    SUM(CASE WHEN bc.status = 'damaged' THEN 1 ELSE 0 END) as damaged_copies,
    SUM(CASE WHEN bc.status = 'maintenance' THEN 1 ELSE 0 END) as maintenance_copies
FROM books b
LEFT JOIN categories c ON b.category_id = c.id
LEFT JOIN book_copies bc ON b.id = bc.book_id AND bc.is_active = 1
WHERE b.is_active = 1";

$params = [];

if ($filter_category) {
    $query .= " AND (b.category_id = ? OR b.category LIKE ?)";
    $params[] = $filter_category;
    $params[] = "%$filter_category%";
}

if ($filter_search) {
    $query .= " AND (b.title LIKE ? OR b.author LIKE ? OR b.isbn LIKE ?)";
    $searchTerm = "%$filter_search%";
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

$query .= " GROUP BY b.id";

// Apply status filter
if ($filter_status === 'available') {
    $query .= " HAVING available_copies > 0";
} elseif ($filter_status === 'low_stock') {
    $query .= " HAVING available_copies > 0 AND available_copies < 3";
} elseif ($filter_status === 'no_copies') {
    $query .= " HAVING total_copies = 0 OR total_copies IS NULL";
}

$query .= " ORDER BY b.title ASC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$books = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Generate Excel file
header('Content-Type: application/vnd.ms-excel');
header('Content-Disposition: attachment; filename="books_export_' . date('Y-m-d') . '.xls"');
header('Cache-Control: max-age=0');

// Create Excel file with HTML table format (works with Excel)
echo '<html>';
echo '<head>';
echo '<meta charset="UTF-8">';
echo '<style>';
echo 'th { background-color: #4CAF50; color: white; font-weight: bold; }';
echo 'td, th { border: 1px solid #ddd; padding: 8px; }';
echo 'tr:nth-child(even) { background-color: #f2f2f2; }';
echo '.available { color: green; }';
echo '.low-stock { color: orange; }';
echo '.unavailable { color: red; }';
echo '</style>';
echo '</head>';
echo '<body>';

echo '<table border="1">';
echo '<thead>';
echo '<tr>';
echo '<th>ID</th>';
echo '<th>Title</th>';
echo '<th>Author</th>';
echo '<th>ISBN</th>';
echo '<th>Category</th>';
echo '<th>Publisher</th>';
echo '<th>Year</th>';
echo '<th>Price (₱)</th>';
echo '<th>Total Copies</th>';
echo '<th>Available</th>';
echo '<th>Borrowed</th>';
echo '<th>Reserved</th>';
echo '<th>Lost</th>';
echo '<th>Damaged</th>';
echo '<th>Maintenance</th>';
echo '<th>Status</th>';
echo '<th>Created Date</th>';
echo '<th>Last Updated</th>';
echo '</tr>';
echo '</thead>';
echo '<tbody>';

foreach ($books as $book) {
    // Determine status class
    $available = $book['available_copies'] ?? 0;
    $total = $book['total_copies'] ?? 0;
    
    if ($available == 0) {
        $status = 'Out of Stock';
        $status_class = 'unavailable';
    } elseif ($available < 3) {
        $status = 'Low Stock';
        $status_class = 'low-stock';
    } else {
        $status = 'Available';
        $status_class = 'available';
    }
    
    if ($total == 0) {
        $status = 'No Copies';
        $status_class = 'unavailable';
    }
    
    $category = $book['category_name'] ?: $book['category'] ?: 'Uncategorized';
    
    echo '<tr>';
    echo '<td>' . $book['id'] . '</td>';
    echo '<td>' . htmlspecialchars($book['title'] ?? '') . '</td>';
    echo '<td>' . htmlspecialchars($book['author'] ?? '') . '</td>';
    echo '<td>' . htmlspecialchars($book['isbn'] ?? '') . '</td>';
    echo '<td>' . htmlspecialchars($category) . '</td>';
    echo '<td>' . htmlspecialchars($book['publisher'] ?? '') . '</td>';
    echo '<td>' . ($book['year_published'] ?: '') . '</td>';
    echo '<td>' . number_format($book['price'] ?? 0, 2) . '</td>';
    echo '<td>' . ($book['total_copies'] ?? 0) . '</td>';
    echo '<td>' . ($book['available_copies'] ?? 0) . '</td>';
    echo '<td>' . ($book['borrowed_copies'] ?? 0) . '</td>';
    echo '<td>' . ($book['reserved_copies'] ?? 0) . '</td>';
    echo '<td>' . ($book['lost_copies'] ?? 0) . '</td>';
    echo '<td>' . ($book['damaged_copies'] ?? 0) . '</td>';
    echo '<td>' . ($book['maintenance_copies'] ?? 0) . '</td>';
    echo '<td class="' . $status_class . '">' . $status . '</td>';
    echo '<td>' . date('Y-m-d', strtotime($book['created_at'])) . '</td>';
    echo '<td>' . ($book['updated_at'] ? date('Y-m-d', strtotime($book['updated_at'])) : '') . '</td>';
    echo '</tr>';
}

echo '</tbody>';
echo '</table>';
echo '</body>';
echo '</html>';