<?php
// Manage Books page with enhanced design and functionality
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();

// Only staff roles (admin, librarian, assistant) should access this page.
if (!in_array(current_user()['role'], ['admin','librarian','assistant'], true)) {
    header('Location: dashboard.php');
    exit;
}

$pdo = DB::conn();

// Handle filtering
$filter_category = $_GET['category'] ?? '';
$filter_search = $_GET['search'] ?? '';
$filter_status = $_GET['status'] ?? '';
$filter_archive = $_GET['archive_filter'] ?? '';

// Pagination parameters
$current_page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$books_per_page = 6;
$offset = ($current_page - 1) * $books_per_page;

// Archive pagination
$archive_page = isset($_GET['archive_page']) ? max(1, (int)$_GET['archive_page']) : 1;
$archive_per_page = 10;
$archive_offset = ($archive_page - 1) * $archive_per_page;

// Get summary statistics - removed total_inventory_value
$stats_query = "SELECT 
    COUNT(DISTINCT b.id) as total_titles,
    COUNT(bc.id) as total_copies,
    SUM(CASE WHEN bc.status = 'available' THEN 1 ELSE 0 END) as available_copies,
    COUNT(DISTINCT b.category) as total_categories
    FROM books b
    LEFT JOIN book_copies bc ON b.id = bc.book_id
    WHERE b.is_active = 1";

$stats_stmt = $pdo->prepare($stats_query);
$stats_stmt->execute();
$stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

// Get archive statistics
$archive_stats_query = "SELECT 
    COUNT(*) as total_archived,
    COUNT(CASE WHEN archive_status = 'deleted' THEN 1 END) as pending_restore,
    COUNT(CASE WHEN archive_status = 'restored' THEN 1 END) as restored_count
    FROM books_archive";

$archive_stats_stmt = $pdo->prepare($archive_stats_query);
$archive_stats_stmt->execute();
$archive_stats = $archive_stats_stmt->fetch(PDO::FETCH_ASSOC);

// Build query with filters for total count
$count_query = "SELECT COUNT(DISTINCT b.id) as total 
                FROM books b
                WHERE b.is_active = 1";
$count_params = [];

if ($filter_category) {
    $count_query .= " AND (b.category_id = ? OR b.category LIKE ?)";
    $count_params[] = $filter_category;
    $count_params[] = "%$filter_category%";
}

if ($filter_search) {
    $count_query .= " AND (b.title LIKE ? OR b.author LIKE ? OR b.isbn LIKE ?)";
    $searchTerm = "%$filter_search%";
    $count_params[] = $searchTerm;
    $count_params[] = $searchTerm;
    $count_params[] = $searchTerm;
}

// Execute count query
$count_stmt = $pdo->prepare($count_query);
$count_stmt->execute($count_params);
$total_books = $count_stmt->fetchColumn();
$total_pages = ceil($total_books / $books_per_page);

// Build query with filters for paginated results
$query = "SELECT b.*, 
                 COUNT(DISTINCT bc.id) as total_copies,
                 SUM(CASE WHEN bc.status = 'available' THEN 1 ELSE 0 END) as available_copies
          FROM books b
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

$query .= " ORDER BY b.title ASC LIMIT ? OFFSET ?";
$params[] = $books_per_page;
$params[] = $offset;

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$books = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get archive records
$archive_query = "SELECT ba.*, u1.name as deleted_by_name, u2.name as restored_by_name
                  FROM books_archive ba
                  LEFT JOIN users u1 ON ba.deleted_by = u1.id
                  LEFT JOIN users u2 ON ba.restored_by = u2.id
                  WHERE 1=1";
$archive_params = [];

if ($filter_archive === 'deleted') {
    $archive_query .= " AND ba.archive_status = 'deleted'";
} elseif ($filter_archive === 'restored') {
    $archive_query .= " AND ba.archive_status = 'restored'";
}

// Search in archive
if ($filter_search) {
    $archive_query .= " AND (ba.title LIKE ? OR ba.author LIKE ? OR ba.isbn LIKE ?)";
    $searchTerm = "%$filter_search%";
    $archive_params[] = $searchTerm;
    $archive_params[] = $searchTerm;
    $archive_params[] = $searchTerm;
}

// Get total archive count for pagination
$archive_count_query = str_replace("SELECT ba.*, u1.name as deleted_by_name, u2.name as restored_by_name", "SELECT COUNT(*) as total", $archive_query);
$archive_count_stmt = $pdo->prepare($archive_count_query);
$archive_count_stmt->execute($archive_params);
$total_archived = $archive_count_stmt->fetchColumn();
$total_archive_pages = ceil($total_archived / $archive_per_page);

// Get paginated archive records
$archive_query .= " ORDER BY ba.deleted_at DESC LIMIT ? OFFSET ?";
$archive_params[] = $archive_per_page;
$archive_params[] = $archive_offset;

$archive_stmt = $pdo->prepare($archive_query);
$archive_stmt->execute($archive_params);
$archive_books = $archive_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get categories for filter dropdown
$categories_stmt = $pdo->query("SELECT * FROM categories WHERE is_active = 1 ORDER BY name");
$categories = $categories_stmt->fetchAll(PDO::FETCH_ASSOC);

// Also get unique category names from books table for backward compatibility
$book_categories_stmt = $pdo->query("SELECT DISTINCT category FROM books WHERE category IS NOT NULL AND category != '' ORDER BY category");
$book_categories = $book_categories_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get library map configuration for slot validation
$library_map_stmt = $pdo->query("SELECT * FROM library_map_config WHERE is_active = 1 ORDER BY section");
$library_map = $library_map_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get pending book requests for staff view
$pending_requests_stmt = $pdo->query("
    SELECT br.*, u.name as requester_name,
           CASE 
               WHEN br.status = 'pending' THEN 'Pending'
               WHEN br.status = 'approved' THEN 'Approved'
               WHEN br.status = 'rejected' THEN 'Rejected'
               WHEN br.status = 'completed' THEN 'Completed'
               ELSE br.status
           END as status_display
    FROM book_requests br
    LEFT JOIN users u ON br.requested_by_user = u.id
    WHERE br.status = 'pending'
    ORDER BY br.created_at DESC
    LIMIT 50
");
$pending_requests = $pending_requests_stmt->fetchAll(PDO::FETCH_ASSOC);
$pending_requests_count = count($pending_requests);

// Get all book requests for the tab
$all_requests_stmt = $pdo->query("
    SELECT br.*, u.name as requester_name,
           CASE 
               WHEN br.status = 'pending' THEN 'Pending'
               WHEN br.status = 'approved' THEN 'Approved'
               WHEN br.status = 'rejected' THEN 'Rejected'
               WHEN br.status = 'completed' THEN 'Completed'
               ELSE br.status
           END as status_display,
           CASE br.status
               WHEN 'pending' THEN 'status-pending'
               WHEN 'approved' THEN 'status-approved'
               WHEN 'rejected' THEN 'status-rejected'
               WHEN 'completed' THEN 'status-completed'
               ELSE ''
           END as status_class
    FROM book_requests br
    LEFT JOIN users u ON br.requested_by_user = u.id
    ORDER BY br.created_at DESC
    LIMIT 100
");
$all_requests = $all_requests_stmt->fetchAll(PDO::FETCH_ASSOC);

// Set the current user ID for the archive trigger
$current_user_id = current_user()['id'] ?? null;
if ($current_user_id) {
    $pdo->exec("SET @current_user_id = {$current_user_id}");
}

include __DIR__ . '/_header.php';
?>

<div class="page-header">
    <h1>
        <i class="fa fa-book"></i>
        Book Inventory Management
    </h1>
    <p class="subtitle">Manage the library catalogue, process book requests, and update records</p>
</div>

<!-- Summary Stats - Removed Inventory Value -->
<div class="summary-stats">
    <div class="stat-item">
        <i class="fa fa-book"></i>
        <div>
            <h4><?= $stats['total_titles'] ?? 0 ?></h4>
            <span>Total Titles</span>
        </div>
    </div>
    <div class="stat-item">
        <i class="fa fa-copy"></i>
        <div>
            <h4><?= $stats['total_copies'] ?? 0 ?></h4>
            <span>Total Copies</span>
        </div>
    </div>
    <div class="stat-item">
        <i class="fa fa-check-circle"></i>
        <div>
            <h4><?= $stats['available_copies'] ?? 0 ?></h4>
            <span>Available Copies</span>
        </div>
    </div>
</div>

<!-- Tabs Navigation -->
<div class="tabs-container">
    <div class="tabs">
        <button class="tab-link active" onclick="openTab(event, 'books-tab')">
            <i class="fa fa-book"></i>
            Book Catalogue
            <span class="badge"><?= $total_books ?></span>
        </button>
        <button class="tab-link" onclick="openTab(event, 'archive-tab')">
            <i class="fa fa-archive"></i>
            Archive History
            <span class="badge"><?= $archive_stats['total_archived'] ?? 0 ?></span>
            <?php if (($archive_stats['pending_restore'] ?? 0) > 0): ?>
                <span class="badge badge-warning" style="margin-left: 5px;"><?= $archive_stats['pending_restore'] ?? 0 ?> pending</span>
            <?php endif; ?>
        </button>
        <button class="tab-link" onclick="openTab(event, 'requests-tab')">
            <i class="fa fa-inbox"></i>
            Book Requests
            <span class="badge"><?= count($all_requests) ?></span>
            <?php if ($pending_requests_count > 0): ?>
                <span class="badge badge-warning" style="margin-left: 5px;"><?= $pending_requests_count ?> pending</span>
            <?php endif; ?>
        </button>
        <button class="tab-link" onclick="openTab(event, 'ai-tab')">
            <i class="fa fa-robot"></i>
            AI Recommendations
            <span class="badge" id="aiRecommendationCountTab">0</span>
        </button>
    </div>
</div>

<!-- Books Tab -->
<div id="books-tab" class="tab-content active">
    <div class="card">
        <div class="card-header">
            <div class="flex-space-between">
                <h3>
                    <i class="fa fa-list"></i>
                    Book Catalogue
                    <span class="badge"><?= $total_books ?> books</span>
                </h3>
                <div class="header-actions">
                    <?php if (in_array(current_user()['role'], ['admin','librarian'], true)): ?>
                        <button id="btnRequestBook" class="btn btn-primary" style="margin-right: 10px;">
                            <i class="fa fa-plus"></i>
                            Request New Book
                        </button>
                    <?php endif; ?>
                    <!-- Generate Books Button -->
                    <button id="btnGenerateBooks" class="btn btn-success" onclick="generateBooksExcel()">
                        <i class="fa fa-file-excel-o"></i>
                        Generate Books
                    </button>
                </div>
            </div>
        </div>

        <!-- Filter Section -->
        <div class="filter-section">
            <form method="GET" class="filter-form">
                <input type="hidden" name="page" value="1">
                
                <div class="filter-row">
                    <div class="filter-group">
                        <label for="search">
                            <i class="fa fa-search"></i>
                            Search
                        </label>
                        <input type="text" 
                               id="search" 
                               name="search" 
                               value="<?= htmlspecialchars($filter_search) ?>"
                               placeholder="Title, Author, or ISBN..."
                               class="filter-input">
                    </div>
                    
                    <div class="filter-group">
                        <label for="category">
                            <i class="fa fa-tag"></i>
                            Category
                        </label>
                        <select id="category" name="category" class="filter-select">
                            <option value="">All Categories</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= $cat['id'] ?>" 
                                    <?= $filter_category == $cat['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($cat['name']) ?>
                                </option>
                            <?php endforeach; ?>
                            <?php foreach ($book_categories as $cat): ?>
                                <?php if ($cat['category']): ?>
                                    <option value="<?= htmlspecialchars($cat['category']) ?>" 
                                        <?= $filter_category == $cat['category'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($cat['category']) ?> (from books)
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label for="status">
                            <i class="fa fa-filter"></i>
                            Filter
                        </label>
                        <select id="status" name="status" class="filter-select">
                            <option value="">All Books</option>
                            <option value="available" <?= $filter_status == 'available' ? 'selected' : '' ?>>Available</option>
                            <option value="low_stock" <?= $filter_status == 'low_stock' ? 'selected' : '' ?>>Low Stock</option>
                            <option value="no_copies" <?= $filter_status == 'no_copies' ? 'selected' : '' ?>>No Copies</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <button type="submit" class="btn btn-secondary">
                            <i class="fa fa-filter"></i>
                            Apply Filters
                        </button>
                        <a href="manage_books.php" class="btn btn-outline">
                            <i class="fa fa-refresh"></i>
                            Clear
                        </a>
                    </div>
                </div>
            </form>
        </div>

        <div class="card-body">
            <?php if (empty($books)): ?>
                <div class="empty-state">
                    <div class="empty-icon">
                        <i class="fa fa-book-open"></i>
                    </div>
                    <h3>No Books Found</h3>
                    <p>No books match your search criteria. Try different filters or request a new book.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Cover</th>
                                <th>Title</th>
                                <th>Author</th>
                                <th>ISBN</th>
                                <th>Category</th>
                                <th>Year</th>
                                <th>Price</th>
                                <th class="text-center">
                                    <i class="fa fa-copy" title="Total Copies"></i>
                                </th>
                                <th class="text-center">
                                    <i class="fa fa-check-circle" title="Available Copies"></i>
                                </th>
                                <th>Status</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($books as $book): 
                                // Determine availability status
                                $available_copies = $book['available_copies'] ?? 0;
                                $total_copies = $book['total_copies'] ?? 0;
                                $availability_class = $available_copies == 0 ? 'status-unavailable' : 
                                                    ($available_copies < 3 ? 'status-low' : 'status-available');
                                $availability_text = $available_copies == 0 ? 'Out of Stock' : 
                                                    ($available_copies < 3 ? 'Low Stock' : 'Available');
                                
                                // Check for cover image
                                $cover_image = $book['cover_image_cache'] ?? $book['cover_image'] ?? null;
                                $cover_url = $cover_image ? '../uploads/covers/' . htmlspecialchars($cover_image) : '../assets/images/default-book-cover.jpg';
                                
                                // Format price
                                $price = $book['price'] ?? 0;
                                $formatted_price = $price > 0 ? '₱' . number_format($price, 2) : '₱0.00';
                            ?>
                                <tr data-id="<?= (int)$book['id'] ?>"
                                    data-title="<?= htmlspecialchars($book['title'] ?? '') ?>"
                                    data-author="<?= htmlspecialchars($book['author'] ?? '') ?>"
                                    data-isbn="<?= htmlspecialchars($book['isbn'] ?? '') ?>"
                                    data-category-id="<?= (int)$book['category_id'] ?? '' ?>"
                                    data-category="<?= htmlspecialchars($book['category'] ?? '') ?>"
                                    data-publisher="<?= htmlspecialchars($book['publisher'] ?? '') ?>"
                                    data-year="<?= (int)($book['year_published'] ?? 0) ?>"
                                    data-price="<?= $price ?>"
                                    data-description="<?= htmlspecialchars($book['description'] ?? '') ?>"
                                    data-cover-image="<?= htmlspecialchars($cover_image ?? '') ?>">
                                    <td class="text-center">
                                        <div class="book-cover-container">
                                            <img src="<?= $cover_url ?>" 
                                                 alt="Book Cover" 
                                                 class="book-cover-preview"
                                                 onerror="this.src='../assets/images/default-book-cover.jpg'">
                                        </div>
                                    </td>
                                    <td>
                                        <div class="book-title">
                                            <strong><?= htmlspecialchars($book['title'] ?? '') ?></strong>
                                            <?php if ($book['publisher']): ?>
                                                <small class="text-muted"><?= htmlspecialchars($book['publisher']) ?></small>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td><?= htmlspecialchars($book['author'] ?? '') ?></td>
                                    <td>
                                        <?php if ($book['isbn']): ?>
                                            <span class="isbn-badge"><?= htmlspecialchars($book['isbn']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">No ISBN</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($book['category']): ?>
                                            <span class="category-badge"><?= htmlspecialchars($book['category']) ?></span>
                                        <?php elseif ($book['category_id']): 
                                            // Try to find category name from categories table
                                            foreach ($categories as $cat) {
                                                if ($cat['id'] == $book['category_id']) {
                                                    echo '<span class="category-badge">' . htmlspecialchars($cat['name']) . '</span>';
                                                    break;
                                                }
                                            }
                                        ?>
                                        <?php else: ?>
                                            <span class="text-muted">Uncategorized</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $book['year_published'] ?: '-' ?></td>
                                    <td>
                                        <span class="price-badge"><?= $formatted_price ?></span>
                                    </td>
                                    <td class="text-center">
                                        <a href="#" onclick="showCopies(<?= $book['id'] ?>); return false;" title="View all copies">
                                            <span class="badge badge-outline"><?= $total_copies ?></span>
                                        </a>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge <?= $availability_class ?>">
                                            <?= $available_copies ?>
                                        </span>
                                        <small class="text-muted d-block"><?= $availability_text ?></small>
                                    </td>
                                    <td>
                                        <?php if ($total_copies == 0): ?>
                                            <span class="text-warning">
                                                <i class="fa fa-exclamation-triangle"></i>
                                                No copies
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="action-buttons">
                                            <button class="btn-icon btn-view" 
                                                    onclick="viewBook(<?= $book['id'] ?>)"
                                                    title="View Details">
                                                <i class="fa fa-eye"></i>
                                            </button>
                                            <button class="btn-icon btn-edit edit-book-btn" 
                                                    data-id="<?= (int)$book['id'] ?>"
                                                    title="Edit Book">
                                                <i class="fa fa-pencil"></i>
                                            </button>
                                            <button class="btn-icon btn-copy add-copies-btn" 
                                                    data-id="<?= (int)$book['id'] ?>"
                                                    data-title="<?= htmlspecialchars($book['title'] ?? '') ?>"
                                                    title="Add Copies">
                                                <i class="fa fa-copy"></i>
                                            </button>
                                            <?php if (in_array(current_user()['role'], ['admin','librarian'], true)): ?>
                                                <button class="btn-icon btn-delete archive-book-btn" 
                                                        data-id="<?= (int)$book['id'] ?>"
                                                        data-title="<?= htmlspecialchars($book['title'] ?? '') ?>"
                                                        title="Archive Book">
                                                    <i class="fa fa-archive"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Pagination -->
                <div class="pagination">
                    <?php if ($total_pages > 1): ?>
                        <div class="pagination-info">
                            Showing <?= min($books_per_page, count($books)) ?> of <?= $total_books ?> books
                        </div>
                        <div class="pagination-controls">
                            <?php if ($current_page > 1): ?>
                                <a href="?<?= http_build_query(array_merge($_GET, ['page' => $current_page - 1])) ?>" 
                                   class="btn btn-outline">
                                    <i class="fa fa-chevron-left"></i>
                                    Previous
                                </a>
                            <?php endif; ?>
                            
                            <div class="page-numbers">
                                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                    <?php if ($i == 1 || $i == $total_pages || ($i >= $current_page - 2 && $i <= $current_page + 2)): ?>
                                        <a href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>"
                                           class="page-number <?= $i == $current_page ? 'active' : '' ?>">
                                            <?= $i ?>
                                        </a>
                                    <?php elseif ($i == $current_page - 3 || $i == $current_page + 3): ?>
                                        <span class="page-dots">...</span>
                                    <?php endif; ?>
                                <?php endfor; ?>
                            </div>
                            
                            <?php if ($current_page < $total_pages): ?>
                                <a href="?<?= http_build_query(array_merge($_GET, ['page' => $current_page + 1])) ?>"
                                   class="btn btn-outline">
                                    Next
                                    <i class="fa fa-chevron-right"></i>
                                </a>
                            <?php endif; ?>
                            </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Archive History Tab -->
<div id="archive-tab" class="tab-content">
    <div class="card">
        <div class="card-header">
            <div class="flex-space-between">
                <h3>
                    <i class="fa fa-archive"></i>
                    Archive History
                    <span class="badge"><?= $archive_stats['total_archived'] ?? 0 ?> records</span>
                </h3>
                <div>
                    <button class="btn btn-outline" onclick="refreshArchiveList()">
                        <i class="fa fa-refresh"></i>
                        Refresh
                    </button>
                </div>
            </div>
        </div>
        
        <div class="filter-section">
            <form method="GET" class="filter-form">
                <input type="hidden" name="archive_page" value="1">
                <input type="hidden" id="active_tab" name="tab" value="archive-tab">
                
                <div class="filter-row">
                    <div class="filter-group">
                        <label for="archive_search">
                            <i class="fa fa-search"></i>
                            Search Archive
                        </label>
                        <input type="text" 
                               id="archive_search" 
                               name="search" 
                               value="<?= htmlspecialchars($filter_search) ?>"
                               placeholder="Search archived books..."
                               class="filter-input">
                    </div>
                    
                    <div class="filter-group">
                        <label for="archive_filter">
                            <i class="fa fa-filter"></i>
                            Status
                        </label>
                        <select id="archive_filter" name="archive_filter" class="filter-select">
                            <option value="">All Records</option>
                            <option value="deleted" <?= $filter_archive == 'deleted' ? 'selected' : '' ?>>Deleted (Pending Restore)</option>
                            <option value="restored" <?= $filter_archive == 'restored' ? 'selected' : '' ?>>Restored</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <button type="submit" class="btn btn-secondary">
                            <i class="fa fa-filter"></i>
                            Apply Filters
                        </button>
                        <a href="manage_books.php?tab=archive-tab" class="btn btn-outline">
                            <i class="fa fa-refresh"></i>
                            Clear
                        </a>
                    </div>
                </div>
            </form>
        </div>
        
        <div class="card-body">
            <?php if (empty($archive_books)): ?>
                <div class="empty-state">
                    <div class="empty-icon">
                        <i class="fa fa-archive"></i>
                    </div>
                    <h3>No Archived Books</h3>
                    <p>The archive is empty. When books are archived, they will appear here.</p>
                </div>
            <?php else: ?>
                <div class="archive-stats-summary">
                    <div class="stat-item small">
                        <i class="fa fa-clock"></i>
                        <div>
                            <h4><?= $archive_stats['pending_restore'] ?? 0 ?></h4>
                            <span>Pending Restore</span>
                        </div>
                    </div>
                    <div class="stat-item small">
                        <i class="fa fa-check-circle"></i>
                        <div>
                            <h4><?= $archive_stats['restored_count'] ?? 0 ?></h4>
                            <span>Restored</span>
                        </div>
                    </div>
                </div>
                
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Original ID</th>
                                <th>Title</th>
                                <th>Author</th>
                                <th>ISBN</th>
                                <th>Archive At</th>
                                <th>Status</th>
                                <th>Restored At</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($archive_books as $archive): 
                                $status_class = $archive['archive_status'] === 'deleted' ? 'status-pending' : 'status-completed';
                                $status_text = $archive['archive_status'] === 'deleted' ? 'Pending Restore' : 'Restored';
                            ?>
                                <tr>
                                    <td><span class="badge">#<?= $archive['original_book_id'] ?></span></td>
                                    <td>
                                        <strong><?= htmlspecialchars($archive['title']) ?></strong>
                                    </td>
                                    <td><?= htmlspecialchars($archive['author']) ?></td>
                                    <td>
                                        <?php if ($archive['isbn']): ?>
                                            <span class="isbn-badge"><?= htmlspecialchars($archive['isbn']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= date('M d, Y', strtotime($archive['deleted_at'])) ?>
                                        <br><small class="text-muted"><?= date('h:i A', strtotime($archive['deleted_at'])) ?></small>
                                    </td>
                                    <td>
                                        <span class="request-status-badge <?= $status_class ?>">
                                            <?= $status_text ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($archive['restored_at']): ?>
                                            <?= date('M d, Y', strtotime($archive['restored_at'])) ?>
                                            <br><small class="text-muted">by <?= htmlspecialchars($archive['restored_by_name'] ?: 'Unknown') ?></small>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="action-buttons">
                                            <button class="btn-icon btn-view" 
                                                    onclick="viewArchivedBook(<?= $archive['id'] ?>)"
                                                    title="View Details">
                                                <i class="fa fa-eye"></i>
                                            </button>
                                            <?php if ($archive['archive_status'] === 'deleted' && in_array(current_user()['role'], ['admin','librarian'], true)): ?>
                                                <button class="btn-icon btn-success restore-book-btn" 
                                                        data-id="<?= $archive['id'] ?>"
                                                        data-title="<?= htmlspecialchars($archive['title']) ?>"
                                                        title="Restore Book">
                                                    <i class="fa fa-refresh"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Archive Pagination -->
                <?php if ($total_archive_pages > 1): ?>
                <div class="pagination">
                    <div class="pagination-info">
                        Showing <?= min($archive_per_page, count($archive_books)) ?> of <?= $total_archived ?> archived records
                    </div>
                    <div class="pagination-controls">
                        <?php if ($archive_page > 1): ?>
                            <a href="?<?= http_build_query(array_merge($_GET, ['archive_page' => $archive_page - 1, 'tab' => 'archive-tab'])) ?>" 
                               class="btn btn-outline">
                                <i class="fa fa-chevron-left"></i>
                                Previous
                            </a>
                        <?php endif; ?>
                        
                        <div class="page-numbers">
                            <?php for ($i = 1; $i <= $total_archive_pages; $i++): ?>
                                <?php if ($i == 1 || $i == $total_archive_pages || ($i >= $archive_page - 2 && $i <= $archive_page + 2)): ?>
                                    <a href="?<?= http_build_query(array_merge($_GET, ['archive_page' => $i, 'tab' => 'archive-tab'])) ?>"
                                       class="page-number <?= $i == $archive_page ? 'active' : '' ?>">
                                        <?= $i ?>
                                    </a>
                                <?php elseif ($i == $archive_page - 3 || $i == $archive_page + 3): ?>
                                    <span class="page-dots">...</span>
                                <?php endif; ?>
                            <?php endfor; ?>
                        </div>
                        
                        <?php if ($archive_page < $total_archive_pages): ?>
                            <a href="?<?= http_build_query(array_merge($_GET, ['archive_page' => $archive_page + 1, 'tab' => 'archive-tab'])) ?>"
                               class="btn btn-outline">
                                Next
                                <i class="fa fa-chevron-right"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Requests Tab -->
<div id="requests-tab" class="tab-content">
    <div class="card">
        <div class="card-header">
            <div class="flex-space-between">
                <h3>
                    <i class="fa fa-inbox"></i>
                    Book Requests
                    <span class="badge"><?= count($all_requests) ?> requests</span>
                    <?php if ($pending_requests_count > 0): ?>
                        <span class="badge badge-warning" style="margin-left: 10px;"><?= $pending_requests_count ?> pending</span>
                    <?php endif; ?>
                </h3>
                <div>
                    <button id="btnRequestBookTab" class="btn btn-primary">
                        <i class="fa fa-plus"></i>
                        New Book Request
                    </button>
                </div>
            </div>
        </div>
        
        <div class="card-body">
            <!-- Request Stats -->
            <div class="summary-stats" style="margin-bottom: 20px;">
                <div class="stat-item">
                    <i class="fa fa-clock"></i>
                    <div>
                        <h4><?= $pending_requests_count ?></h4>
                        <span>Pending</span>
                    </div>
                </div>
                <?php 
                    $approved_count = 0;
                    $rejected_count = 0;
                    $completed_count = 0;
                    foreach ($all_requests as $req) {
                        if ($req['status'] === 'approved') $approved_count++;
                        if ($req['status'] === 'rejected') $rejected_count++;
                        if ($req['status'] === 'completed') $completed_count++;
                    }
                ?>
                <div class="stat-item">
                    <i class="fa fa-check-circle"></i>
                    <div>
                        <h4><?= $approved_count ?></h4>
                        <span>Approved</span>
                    </div>
                </div>
                <div class="stat-item">
                    <i class="fa fa-times-circle"></i>
                    <div>
                        <h4><?= $rejected_count ?></h4>
                        <span>Rejected</span>
                    </div>
                </div>
                <div class="stat-item">
                    <i class="fa fa-check-double"></i>
                    <div>
                        <h4><?= $completed_count ?></h4>
                        <span>Completed</span>
                    </div>
                </div>
            </div>
            
            <!-- Requests Table -->
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Author</th>
                            <th>Requester</th>
                            <th>Category</th>
                            <th>Price</th>
                            <th>Reason</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($all_requests as $request): ?>
                            <tr data-request-id="<?= $request['id'] ?>" class="<?= $request['status'] === 'pending' ? 'row-pending' : '' ?>">
                                <td>
                                    <strong><?= htmlspecialchars($request['title']) ?></strong>
                                    <?php if ($request['isbn']): ?>
                                        <br><small class="text-muted">ISBN: <?= htmlspecialchars($request['isbn']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($request['author']) ?></td>
                                <td>
                                    <?= htmlspecialchars($request['requester_name'] ?: $request['requested_by_name'] ?: 'Unknown') ?>
                                    <br><small class="text-muted"><?= $request['requested_by_type'] ?></small>
                                </td>
                                <td>
                                    <?php if ($request['category']): ?>
                                        <span class="category-badge"><?= htmlspecialchars($request['category']) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">Uncategorized</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="price-badge">₱<?= number_format($request['price'] ?? 0, 2) ?></span>
                                </td>
                                <td>
                                    <?php if ($request['reason']): ?>
                                        <div class="reason-text" title="<?= htmlspecialchars($request['reason']) ?>">
                                            <?= nl2br(htmlspecialchars(substr($request['reason'], 0, 50))) ?><?= strlen($request['reason']) > 50 ? '...' : '' ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted">No reason provided</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="request-status-badge <?= $request['status_class'] ?>">
                                        <?= $request['status_display'] ?>
                                    </span>
                                    <?php if ($request['status'] === 'approved' && $request['copies_added'] > 0): ?>
                                        <br><small class="text-success"><?= $request['copies_added'] ?> copies added</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= date('M d, Y', strtotime($request['created_at'])) ?>
                                    <br><small class="text-muted"><?= date('h:i A', strtotime($request['created_at'])) ?></small>
                                </td>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <?php if (empty($all_requests)): ?>
                <div class="empty-state">
                    <div class="empty-icon">
                        <i class="fa fa-inbox"></i>
                    </div>
                    <h3>No Book Requests</h3>
                    <p>No book requests have been submitted yet.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- AI Recommendations Tab -->
<div id="ai-tab" class="tab-content">
    <div class="card">
        <div class="card-header">
            <h3>
                <i class="fa fa-robot"></i>
                AI Location Recommendations
                <span class="badge" id="aiRecommendationCount">0</span>
            </h3>
        </div>
        <div class="card-body">
            <div id="aiRecommendations">
                <div class="loading">Loading AI recommendations...</div>
            </div>
        </div>
    </div>
</div>

<!-- Request Book Modal -->
<div id="requestBookModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h3 id="requestBookModalTitle">
                <i class="fa fa-plus"></i>
                Request New Book
            </h3>
            <button class="modal-close" onclick="closeRequestBookModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <form id="requestBookForm">
                <div class="form-grid">
                    <div class="form-group full-width">
                        <div class="alert alert-info">
                            <i class="fa fa-info-circle"></i>
                            <strong>Note:</strong> This is a request form. The book will need to be approved by the Financial Department and acquired from storage before it becomes available in the catalogue.
                        </div>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label for="requestTitle">
                            <i class="fa fa-font"></i>
                            Title *
                        </label>
                        <input type="text" 
                               id="requestTitle" 
                               required 
                               placeholder="Enter book title"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="requestAuthor">
                            <i class="fa fa-user"></i>
                            Author *
                        </label>
                        <input type="text" 
                               id="requestAuthor" 
                               required 
                               placeholder="Enter author name"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="requestISBN">
                            <i class="fa fa-barcode"></i>
                            ISBN
                        </label>
                        <input type="text" 
                               id="requestISBN" 
                               placeholder="Enter ISBN"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="requestPrice">
                            <i class="fa fa-money"></i>
                            Price (₱) *
                        </label>
                        <input type="number" 
                               id="requestPrice" 
                               step="0.01"
                               min="0"
                               value="0.00"
                               required
                               placeholder="0.00"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="requestCategory">
                            <i class="fa fa-tag"></i>
                            Category
                        </label>
                        <select id="requestCategory" class="form-control">
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= $cat['id'] ?>"><?= htmlspecialchars($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Or enter custom category:</small>
                        <input type="text" 
                               id="requestCategoryCustom" 
                               placeholder="Enter custom category"
                               class="form-control" style="margin-top: 5px;">
                    </div>
                    
                    <div class="form-group">
                        <label for="requestPublisher">
                            <i class="fa fa-building"></i>
                            Publisher
                        </label>
                        <input type="text" 
                               id="requestPublisher" 
                               placeholder="Enter publisher"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="requestYear">
                            <i class="fa fa-calendar"></i>
                            Year Published
                        </label>
                        <input type="number" 
                               id="requestYear" 
                               min="0" 
                               max="<?= date('Y') ?>"
                               placeholder="YYYY"
                               class="form-control">
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="requestDescription">
                        <i class="fa fa-align-left"></i>
                        Description
                    </label>
                    <textarea id="requestDescription" 
                              rows="3" 
                              placeholder="Enter book description"
                              class="form-control"></textarea>
                </div>
                
                <div class="form-group">
                    <label for="requestReason">
                        <i class="fa fa-comment"></i>
                        Reason for Request *
                    </label>
                    <textarea id="requestReason" 
                              rows="3" 
                              required
                              placeholder="Why are you requesting this book? (e.g., high demand, new curriculum, student requests)"
                              class="form-control"></textarea>
                </div>
                
                <div class="form-section">
                    <h4>
                        <i class="fa fa-box"></i>
                        Acquisition Details
                    </h4>
                    <p class="text-muted">This information helps the custodians acquire the book from storage.</p>
                    
                    <div class="form-group">
                        <label for="requestCopies">
                            <i class="fa fa-copy"></i>
                            Recommended Number of Copies
                        </label>
                        <input type="number" 
                               id="requestCopies" 
                               min="1" 
                               max="20"
                               value="5"
                               class="form-control">
                        <small class="text-muted">How many copies should be acquired initially?</small>
                    </div>
                </div>
            </form>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeRequestBookModal()">
                <i class="fa fa-times"></i>
                Cancel
            </button>
            <button type="button" class="btn btn-primary" id="submitRequest">
                <i class="fa fa-paper-plane"></i>
                Submit Request
            </button>
        </div>
    </div>
</div>

<!-- Edit Book Modal -->
<div id="bookModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h3 id="bookModalTitle">
                <i class="fa fa-edit"></i>
                <span>Edit Book</span>
            </h3>
            <button class="modal-close" onclick="closeModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <form id="bookForm" enctype="multipart/form-data">
                <input type="hidden" id="bookId" />
                <input type="hidden" id="existingCoverImage" />
                
                <div class="form-grid">
                    <div class="form-group full-width">
                        <div class="cover-image-section">
                            <div class="cover-preview-container">
                                <img id="coverPreview" src="../assets/images/default-book-cover.jpg" 
                                     alt="Cover Preview" 
                                     class="cover-preview">
                                <div class="cover-preview-overlay">
                                    <label for="coverImage" class="btn btn-sm btn-outline">
                                        <i class="fa fa-camera"></i>
                                        Change Cover
                                    </label>
                                </div>
                            </div>
                            <div class="cover-info">
                                <label for="coverImage">
                                    <i class="fa fa-image"></i>
                                    Book Cover Image
                                </label>
                                <p class="text-muted small">
                                    Recommended: 300x450px, JPG/PNG/WebP<br>
                                    Max size: 2MB
                                </p>
                                <div id="coverError" class="text-danger small" style="display: none;"></div>
                            </div>
                            <input type="file" 
                                   id="coverImage" 
                                   name="cover_image"
                                   accept="image/*"
                                   style="display: none;"
                                   onchange="previewCover(event)">
                        </div>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label for="bookTitle">
                            <i class="fa fa-font"></i>
                            Title *
                        </label>
                        <input type="text" 
                               id="bookTitle" 
                               required 
                               placeholder="Enter book title"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="bookAuthor">
                            <i class="fa fa-user"></i>
                            Author *
                        </label>
                        <input type="text" 
                               id="bookAuthor" 
                               required 
                               placeholder="Enter author name"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="bookISBN">
                            <i class="fa fa-barcode"></i>
                            ISBN
                        </label>
                        <input type="text" 
                               id="bookISBN" 
                               placeholder="Enter ISBN"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="bookPrice">
                            <i class="fa fa-money"></i>
                            Price (₱) *
                        </label>
                        <input type="number" 
                               id="bookPrice" 
                               step="0.01"
                               min="0"
                               value="0.00"
                               required
                               placeholder="0.00"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="bookCategory">
                            <i class="fa fa-tag"></i>
                            Category
                        </label>
                        <select id="bookCategory" class="form-control">
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= $cat['id'] ?>"><?= htmlspecialchars($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Or enter custom category:</small>
                        <input type="text" 
                               id="bookCategoryCustom" 
                               placeholder="Enter custom category"
                               class="form-control" style="margin-top: 5px;">
                    </div>
                    
                    <div class="form-group">
                        <label for="bookPublisher">
                            <i class="fa fa-building"></i>
                            Publisher
                        </label>
                        <input type="text" 
                               id="bookPublisher" 
                               placeholder="Enter publisher"
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="bookYear">
                            <i class="fa fa-calendar"></i>
                            Year Published
                        </label>
                        <input type="number" 
                               id="bookYear" 
                               min="0" 
                               max="<?= date('Y') ?>"
                               placeholder="YYYY"
                               class="form-control">
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="bookDescription">
                        <i class="fa fa-align-left"></i>
                        Description
                    </label>
                    <textarea id="bookDescription" 
                              rows="3" 
                              placeholder="Enter book description"
                              class="form-control"></textarea>
                </div>
            </form>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeModal()">
                <i class="fa fa-times"></i>
                Cancel
            </button>
            <button type="button" class="btn btn-primary" id="saveBook">
                <i class="fa fa-save"></i>
                Save Changes
            </button>
        </div>
    </div>
</div>

<!-- Add Copies Modal -->
<div id="copiesModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="copiesModalTitle">
                <i class="fa fa-copy"></i>
                Add Copies
            </h3>
            <button class="modal-close" onclick="closeCopiesModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <form id="copiesForm">
                <input type="hidden" id="copyBookId">
                <div class="form-group">
                    <label>
                        <i class="fa fa-book"></i>
                        Book
                    </label>
                    <input type="text" id="copyBookTitle" class="form-control" readonly>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label for="copiesCount">
                            <i class="fa fa-box"></i>
                            Number of Copies *
                        </label>
                        <input type="number" 
                               id="copiesCount" 
                               min="1" 
                               max="50"
                               value="1"
                               required
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="copiesCondition">
                            <i class="fa fa-clipboard-check"></i>
                            Condition *
                        </label>
                        <select id="copiesCondition" class="form-control" required>
                            <option value="new">New</option>
                            <option value="good" selected>Good</option>
                            <option value="fair">Fair</option>
                            <option value="poor">Poor</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="copiesNotes">
                        <i class="fa fa-sticky-note"></i>
                        Notes (Optional)
                    </label>
                    <textarea id="copiesNotes" 
                              rows="2" 
                              placeholder="Any notes about these copies..."
                              class="form-control"></textarea>
                </div>
            </form>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeCopiesModal()">
                <i class="fa fa-times"></i>
                Cancel
            </button>
            <button type="button" class="btn btn-primary" id="saveCopies">
                <i class="fa fa-save"></i>
                Add Copies
            </button>
        </div>
    </div>
</div>

<!-- View Copies Modal -->
<div id="viewCopiesModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h3 id="viewCopiesModalTitle">
                <i class="fa fa-copy"></i>
                Book Copies
            </h3>
            <button class="modal-close" onclick="closeViewCopiesModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <div id="copiesContent">
                <div class="loading">Loading copies...</div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeViewCopiesModal()">
                <i class="fa fa-times"></i>
                Close
            </button>
        </div>
    </div>
</div>

<!-- View Book Modal -->
<div id="viewModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h3 id="viewModalTitle">
                <i class="fa fa-book"></i>
                Book Details
            </h3>
            <button class="modal-close" onclick="closeViewModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <div id="bookDetailsContent"></div>
        </div>
    </div>
</div>

<!-- View Archived Book Modal -->
<div id="viewArchiveModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h3 id="viewArchiveModalTitle">
                <i class="fa fa-archive"></i>
                Archived Book Details
            </h3>
            <button class="modal-close" onclick="closeViewArchiveModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <div id="archiveDetailsContent"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeViewArchiveModal()">
                <i class="fa fa-times"></i>
                Close
            </button>
        </div>
    </div>
</div>

<!-- Restore Book Confirmation Modal -->
<div id="restoreModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="restoreModalTitle">
                <i class="fa fa-refresh"></i>
                Restore Book
            </h3>
            <button class="modal-close" onclick="closeRestoreModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="restoreArchiveId">
            <div class="form-group">
                <label for="restoreNotes">
                    <i class="fa fa-sticky-note"></i>
                    Restoration Notes (Optional)
                </label>
                <textarea id="restoreNotes" 
                          rows="3" 
                          placeholder="Add notes about why this book is being restored..."
                          class="form-control"></textarea>
            </div>
            <div class="alert alert-warning">
                <i class="fa fa-exclamation-triangle"></i>
                <strong>Warning:</strong> Restoring this book will add it back to the active catalogue. If the original ID is taken, it will be added as a new entry.
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeRestoreModal()">
                <i class="fa fa-times"></i>
                Cancel
            </button>
            <button type="button" class="btn btn-success" id="confirmRestoreBtn">
                <i class="fa fa-refresh"></i>
                Restore Book
            </button>
        </div>
    </div>
</div>

<!-- Archive Reason Modal -->
<div id="archiveReasonModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="archiveReasonModalTitle">
                <i class="fa fa-archive"></i>
                Archive Book
            </h3>
            <button class="modal-close" onclick="closeArchiveReasonModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="archiveBookId">
            <div class="form-group">
                <label for="archiveReason">
                    <i class="fa fa-comment"></i>
                    Reason for Archiving *
                </label>
                <textarea id="archiveReason" 
                          rows="4" 
                          required
                          placeholder="Why is this book being archived? (e.g., outdated edition, damaged beyond repair, replaced by newer edition)"
                          class="form-control"></textarea>
                <small class="text-muted">This reason will be saved in the archive record.</small>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeArchiveReasonModal()">
                <i class="fa fa-times"></i>
                Cancel
            </button>
            <button type="button" class="btn btn-danger" id="confirmArchiveBtn">
                <i class="fa fa-archive"></i>
                Archive Book
            </button>
        </div>
    </div>
</div>

<!-- Copy Details Modal -->
<div id="copyDetailsModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="copyDetailsModalTitle">
                <i class="fa fa-copy"></i>
                Copy Details
            </h3>
            <button class="modal-close" onclick="closeCopyDetailsModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <div id="copyDetailsContent"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeCopyDetailsModal()">
                <i class="fa fa-times"></i>
                Close
            </button>
        </div>
    </div>
</div>

<!-- Edit Copy Modal -->
<div id="editCopyModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="editCopyModalTitle">
                <i class="fa fa-edit"></i>
                Edit Copy
            </h3>
            <button class="modal-close" onclick="closeEditCopyModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <form id="editCopyForm">
                <input type="hidden" id="editCopyId">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="editCopyNumber">
                            <i class="fa fa-hashtag"></i>
                            Copy Number
                        </label>
                        <input type="text" 
                               id="editCopyNumber" 
                               required 
                               class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="editBarcode">
                            <i class="fa fa-barcode"></i>
                            Barcode
                        </label>
                        <input type="text" 
                               id="editBarcode" 
                               class="form-control">
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label for="editStatus">
                            <i class="fa fa-circle"></i>
                            Status
                        </label>
                        <select id="editStatus" class="form-control">
                            <option value="available">Available</option>
                            <option value="borrowed">Borrowed</option>
                            <option value="reserved">Reserved</option>
                            <option value="lost">Lost</option>
                            <option value="damaged">Damaged</option>
                            <option value="maintenance">Maintenance</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="editCondition">
                            <i class="fa fa-clipboard-check"></i>
                            Condition
                        </label>
                        <select id="editCondition" class="form-control">
                            <option value="new">New</option>
                            <option value="good">Good</option>
                            <option value="fair">Fair</option>
                            <option value="poor">Poor</option>
                            <option value="damaged">Damaged</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label for="editSection">
                            <i class="fa fa-map-marker"></i>
                            Section
                        </label>
                        <select id="editSection" class="form-control" onchange="checkSlotAvailability()">
                            <option value="">Select Section</option>
                            <option value="A">A</option>
                            <option value="B">B</option>
                            <option value="C">C</option>
                            <option value="D">D</option>
                            <option value="E">E</option>
                            <option value="F">F</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="editShelf">
                            <i class="fa fa-layer-group"></i>
                            Shelf (1-5)
                        </label>
                        <select id="editShelf" class="form-control" onchange="checkSlotAvailability()">
                            <option value="">Select Shelf</option>
                            <option value="1">1</option>
                            <option value="2">2</option>
                            <option value="3">3</option>
                            <option value="4">4</option>
                            <option value="5">5</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label for="editRow">
                            <i class="fa fa-grip-lines"></i>
                            Row (1-6)
                        </label>
                        <select id="editRow" class="form-control" onchange="checkSlotAvailability()">
                            <option value="">Select Row</option>
                            <option value="1">1</option>
                            <option value="2">2</option>
                            <option value="3">3</option>
                            <option value="4">4</option>
                            <option value="5">5</option>
                            <option value="6">6</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="editSlot">
                            <i class="fa fa-box-open"></i>
                            Slot (1-12)
                        </label>
                        <select id="editSlot" class="form-control" onchange="checkSlotAvailability()">
                            <option value="">Select Slot</option>
                            <?php for ($i = 1; $i <= 12; $i++): ?>
                                <option value="<?= $i ?>"><?= $i ?></option>
                            <?php endfor; ?>
                        </select>
                        <div id="slotStatus" class="small mt-1" style="display: none;"></div>
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="editNotes">
                        <i class="fa fa-sticky-note"></i>
                        Notes
                    </label>
                    <textarea id="editNotes" 
                              rows="3" 
                              placeholder="Enter notes about this copy..."
                              class="form-control"></textarea>
                </div>
            </form>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeEditCopyModal()">
                <i class="fa fa-times"></i>
                Cancel
            </button>
            <button type="button" class="btn btn-primary" id="saveEditCopy">
                <i class="fa fa-save"></i>
                Save Changes
            </button>
        </div>
    </div>
</div>

<!-- Slot Occupancy Modal -->
<div id="slotOccupancyModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h3>
                <i class="fa fa-map-marker"></i>
                Slot Occupancy Check
            </h3>
            <button class="modal-close" onclick="closeSlotOccupancyModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <div id="slotOccupancyContent">
                <div class="loading">Checking slot occupancy...</div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeSlotOccupancyModal()">
                <i class="fa fa-times"></i>
                Close
            </button>
        </div>
    </div>
</div>

<!-- View Request Details Modal -->
<div id="viewRequestModal" class="modal">
    <div class="modal-content modal-lg">
        <div class="modal-header">
            <h3 id="viewRequestModalTitle">
                <i class="fa fa-file-text"></i>
                Request Details
            </h3>
            <button class="modal-close" onclick="closeViewRequestModal()">
                <i class="fa fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <div id="requestDetailsContent">
                <div class="loading">Loading request details...</div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeViewRequestModal()">
                <i class="fa fa-times"></i>
                Close
            </button>
        </div>
    </div>
</div>

<style>
    /* Tab Styles */
    .tabs-container {
        margin-bottom: 20px;
    }
    
    .tabs {
        display: flex;
        background: white;
        border-radius: 0.5rem;
        box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        padding: 0.5rem;
    }
    
    .tab-link {
        padding: 0.75rem 1.5rem;
        background: none;
        border: none;
        border-radius: 0.375rem;
        font-size: 0.875rem;
        font-weight: 500;
        color: #6b7280;
        cursor: pointer;
        display: flex;
        align-items: center;
        gap: 0.5rem;
        transition: all 0.2s;
    }
    
    .tab-link:hover {
        background: #f9fafb;
        color: #374151;
    }
    
    .tab-link.active {
        background: #3b82f6;
        color: white;
    }
    
    .tab-link .badge {
        background: rgba(255,255,255,0.2);
        color: inherit;
    }
    
    .tab-link.active .badge {
        background: rgba(255,255,255,0.3);
    }
    
    .tab-content {
        display: none;
    }
    
    .tab-content.active {
        display: block;
    }
    
    /* Request Status Badges */
    .request-status-badge {
        display: inline-block;
        padding: 0.25rem 0.75rem;
        border-radius: 9999px;
        font-size: 0.75rem;
        font-weight: 600;
    }
    
    .status-pending {
        background: #fef3c7;
        color: #92400e;
    }
    
    .status-approved {
        background: #dcfce7;
        color: #166534;
    }
    
    .status-rejected {
        background: #fee2e2;
        color: #991b1b;
    }
    
    .status-completed {
        background: #dbeafe;
        color: #1e40af;
    }
    
    .badge-warning {
        background: #f59e0b;
        color: white;
    }
    
    .row-pending {
        background: #fffbeb;
    }
    
    .row-pending:hover {
        background: #fef3c7;
    }
    
    /* Alert styles */
    .alert {
        padding: 1rem;
        border-radius: 0.375rem;
        margin-bottom: 1rem;
        border-left: 4px solid;
    }
    
    .alert-info {
        background: #f0f9ff;
        border-color: #3b82f6;
        color: #1e40af;
    }
    
    .alert-info i {
        color: #3b82f6;
        margin-right: 0.5rem;
    }
    
    .alert-warning {
        background: #fffbeb;
        border-color: #f59e0b;
        color: #92400e;
    }
    
    /* Button colors */
    .btn-success {
        background: #10b981;
        color: white;
    }
    
    .btn-success:hover {
        background: #059669;
    }
    
    .btn-warning {
        background: #f59e0b;
        color: white;
    }
    
    .btn-warning:hover {
        background: #d97706;
    }
    
    .btn-danger {
        background: #ef4444;
        color: white;
    }
    
    .btn-danger:hover {
        background: #dc2626;
    }
    
    .btn-info {
        background: #06b6d4;
        color: white;
    }
    
    .btn-info:hover {
        background: #0891b2;
    }
    
    /* Header Actions */
    .header-actions {
        display: flex;
        gap: 10px;
    }
    
    /* Slot availability styles */
    .slot-available {
        color: #10b981;
    }
    
    .slot-occupied {
        color: #ef4444;
    }
    
    .slot-checking {
        color: #f59e0b;
    }
    
    .mt-1 {
        margin-top: 0.25rem;
    }
    
    .mt-2 {
        margin-top: 0.5rem;
    }
    
    .mt-3 {
        margin-top: 1rem;
    }
    
    /* Slot occupancy table styles */
    .slot-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.875rem;
    }
    
    .slot-table th {
        background: #f8fafc;
        padding: 0.5rem;
        text-align: center;
        border: 1px solid #e5e7eb;
    }
    
    .slot-table td {
        padding: 0.5rem;
        text-align: center;
        border: 1px solid #e5e7eb;
        cursor: pointer;
        transition: all 0.2s;
    }
    
    .slot-table td:hover {
        background: #f9fafb;
    }
    
    .slot-empty {
        background: #dcfce7;
        color: #166534;
    }
    
    .slot-occupied-book {
        background: #fee2e2;
        color: #991b1b;
    }
    
    .slot-selected {
        background: #3b82f6;
        color: white;
    }
    
    .slot-info {
        margin-top: 1rem;
        padding: 1rem;
        background: #f8fafc;
        border-radius: 0.375rem;
        border-left: 4px solid #3b82f6;
    }
    
    .slot-info h5 {
        margin: 0 0 0.5rem 0;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }
    
    .slot-details {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 0.5rem;
        margin-top: 0.5rem;
    }
    
    .slot-details-item {
        padding: 0.5rem;
        background: white;
        border-radius: 0.25rem;
    }
    
    .slot-details-item label {
        font-weight: 500;
        color: #374151;
        font-size: 0.75rem;
    }
    
    .slot-details-item p {
        margin: 0.25rem 0 0 0;
        font-size: 0.875rem;
    }
    
    /* Price badge styling */
    .price-badge {
        display: inline-block;
        padding: 0.25rem 0.5rem;
        background: #f0f9ff;
        color: #0369a1;
        border-radius: 0.25rem;
        font-size: 0.875rem;
        font-weight: 600;
        border: 1px solid #bae6fd;
    }
    
    /* Reason text styling */
    .reason-text {
        font-size: 0.875rem;
        line-height: 1.4;
        max-width: 200px;
        max-height: 60px;
        overflow: hidden;
    }
    
    /* Archive stats summary */
    .archive-stats-summary {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 1rem;
        margin-bottom: 1.5rem;
    }
    
    .stat-item.small {
        padding: 0.75rem;
    }
    
    .stat-item.small h4 {
        font-size: 1.25rem;
    }
    
    /* Request details styling */
    .request-details {
        padding: 1rem;
    }
    
    .request-details-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 1px solid #e5e7eb;
    }
    
    .request-details-header h4 {
        margin: 0;
        flex: 1;
    }
    
    .request-details-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 1rem;
        margin-bottom: 1.5rem;
    }
    
    .request-details-item {
        padding: 0.75rem;
        background: #f9fafb;
        border-radius: 0.375rem;
    }
    
    .request-details-item label {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        font-weight: 500;
        color: #374151;
        margin-bottom: 0.25rem;
        font-size: 0.875rem;
    }
    
    .request-details-item p {
        margin: 0;
        color: #6b7280;
        font-size: 0.875rem;
    }
    
    .request-details-section {
        margin-top: 1.5rem;
        padding-top: 1.5rem;
        border-top: 1px solid #e5e7eb;
    }
    
    .request-details-section h5 {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin-bottom: 1rem;
    }
    
    .request-description {
        padding: 1rem;
        background: #f8fafc;
        border-radius: 0.375rem;
        font-size: 0.875rem;
        line-height: 1.6;
    }
    
    .request-description p {
        margin: 0.5rem 0;
    }
    
    /* Archive details styling */
    .archive-details {
        padding: 1rem;
    }
    
    .archive-details-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 1px solid #e5e7eb;
    }
    
    .archive-details-header h4 {
        margin: 0;
        flex: 1;
    }
    
    .archive-details-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 1rem;
        margin-bottom: 1.5rem;
    }
    
    .archive-details-item {
        padding: 0.75rem;
        background: #f9fafb;
        border-radius: 0.375rem;
    }
    
    .archive-details-item label {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        font-weight: 500;
        color: #374151;
        margin-bottom: 0.25rem;
        font-size: 0.875rem;
    }
    
    .archive-details-item p {
        margin: 0;
        color: #6b7280;
        font-size: 0.875rem;
    }
    
    .archive-details-section {
        margin-top: 1.5rem;
        padding-top: 1.5rem;
        border-top: 1px solid #e5e7eb;
    }
    
    .archive-details-section h5 {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin-bottom: 1rem;
    }
    
    .archive-description {
        padding: 1rem;
        background: #f8fafc;
        border-radius: 0.375rem;
        font-size: 0.875rem;
        line-height: 1.6;
    }
    
    /* Existing styles remain the same */
    .book-cover-container {
        width: 50px;
        height: 70px;
        margin: 0 auto;
        position: relative;
        overflow: hidden;
        border-radius: 4px;
        box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        background: #f5f5f5;
    }
    
    .book-cover-preview {
        width: 100%;
        height: 100%;
        object-fit: cover;
        transition: transform 0.3s ease;
    }
    
    .book-cover-preview:hover {
        transform: scale(1.05);
    }
    
    .cover-image-section {
        display: flex;
        gap: 1.5rem;
        align-items: flex-start;
        margin-bottom: 1.5rem;
        padding: 1rem;
        background: #f8fafc;
        border-radius: 0.5rem;
        border: 2px dashed #d1d5db;
    }
    
    .cover-preview-container {
        position: relative;
        width: 120px;
        height: 180px;
        flex-shrink: 0;
        border-radius: 6px;
        overflow: hidden;
        box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    }
    
    .cover-preview {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }
    
    .cover-preview-overlay {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: rgba(0,0,0,0.5);
        display: flex;
        align-items: center;
        justify-content: center;
        opacity: 0;
        transition: opacity 0.3s ease;
    }
    
    .cover-preview-container:hover .cover-preview-overlay {
        opacity: 1;
    }
    
    .cover-info {
        flex: 1;
    }
    
    .cover-info label {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin-bottom: 0.5rem;
        font-weight: 600;
        color: #374151;
    }
    
    .page-header {
        margin-bottom: 2rem;
    }
    
    .page-header h1 {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin-bottom: 0.5rem;
    }
    
    .subtitle {
        color: #6b7280;
        font-size: 0.95rem;
    }
    
    .card {
        background: white;
        border-radius: 0.5rem;
        box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        margin-bottom: 2rem;
        overflow: hidden;
    }
    
    .card-header {
        padding: 1rem 1.5rem;
        border-bottom: 1px solid #e5e7eb;
        background: #f9fafb;
    }
    
    .card-header .badge {
        font-size: 0.75rem;
        margin-left: 0.5rem;
        background: #3b82f6;
        color: white;
        padding: 0.25rem 0.5rem;
        border-radius: 0.25rem;
    }
    
    .card-body {
        padding: 1.5rem;
    }
    
    .filter-section {
        padding: 1rem 1.5rem;
        background: #f8fafc;
        border-bottom: 1px solid #e5e7eb;
    }
    
    .filter-form {
        width: 100%;
    }
    
    .filter-row {
        display: grid;
        grid-template-columns: 2fr 1fr 1fr auto;
        gap: 1rem;
        align-items: end;
    }
    
    .filter-group {
        display: flex;
        flex-direction: column;
        gap: 0.25rem;
    }
    
    .filter-group label {
        font-size: 0.875rem;
        font-weight: 500;
        color: #374151;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }
    
    .filter-input, .filter-select {
        padding: 0.5rem 0.75rem;
        border: 1px solid #d1d5db;
        border-radius: 0.375rem;
        font-size: 0.875rem;
    }
    
    .filter-input:focus, .filter-select:focus {
        outline: none;
        border-color: #3b82f6;
        box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
    }
    
    .book-title {
        display: flex;
        flex-direction: column;
        gap: 0.25rem;
    }
    
    .isbn-badge, .category-badge {
        display: inline-block;
        padding: 0.25rem 0.5rem;
        background: #e0f2fe;
        color: #0369a1;
        border-radius: 0.25rem;
        font-size: 0.75rem;
        font-family: monospace;
    }
    
    .category-badge {
        background: #f3e8ff;
        color: #7c3aed;
    }
    
    .status-available {
        background: #dcfce7;
        color: #166534;
    }
    
    .status-low {
        background: #fef3c7;
        color: #92400e;
    }
    
    .status-unavailable {
        background: #fee2e2;
        color: #991b1b;
    }
    
    .action-buttons {
        display: flex;
        gap: 0.5rem;
        justify-content: center;
    }
    
    .btn-icon {
        width: 2rem;
        height: 2rem;
        border: none;
        border-radius: 0.375rem;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: all 0.2s;
    }
    
    .btn-view {
        background: #dbeafe;
        color: #1d4ed8;
    }
    
    .btn-view:hover {
        background: #bfdbfe;
    }
    
    .btn-edit {
        background: #fef3c7;
        color: #92400e;
    }
    
    .btn-edit:hover {
        background: #fde68a;
    }
    
    .btn-copy {
        background: #d1fae5;
        color: #065f46;
    }
    
    .btn-copy:hover {
        background: #a7f3d0;
    }
    
    .btn-delete {
        background: #fee2e2;
        color: #dc2626;
    }
    
    .btn-delete:hover {
        background: #fecaca;
    }
    
    .btn-success {
        background: #10b981;
        color: white;
    }
    
    .btn-success:hover {
        background: #059669;
    }
    
    .pagination {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 1rem;
        margin-top: 2rem;
        padding-top: 1.5rem;
        border-top: 1px solid #e5e7eb;
    }
    
    .pagination-info {
        color: #6b7280;
        font-size: 0.875rem;
    }
    
    .pagination-controls {
        display: flex;
        align-items: center;
        gap: 1rem;
    }
    
    .page-numbers {
        display: flex;
        gap: 0.25rem;
    }
    
    .page-number {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 2rem;
        height: 2rem;
        padding: 0 0.5rem;
        border: 1px solid #d1d5db;
        border-radius: 0.375rem;
        color: #374151;
        text-decoration: none;
        font-size: 0.875rem;
        transition: all 0.2s;
    }
    
    .page-number:hover {
        background: #f9fafb;
    }
    
    .page-number.active {
        background: #3b82f6;
        color: white;
        border-color: #3b82f6;
    }
    
    .page-dots {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 2rem;
        height: 2rem;
        color: #6b7280;
    }
    
    .summary-stats {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 1rem;
        margin-bottom: 2rem;
    }
    
    .stat-item {
        display: flex;
        align-items: center;
        gap: 1rem;
        padding: 1rem;
        background: white;
        border-radius: 0.5rem;
        box-shadow: 0 1px 3px rgba(0,0,0,0.1);
    }
    
    .stat-item i {
        font-size: 1.5rem;
        color: #3b82f6;
    }
    
    .stat-item i.fa-money {
        color: #10b981;
    }
    
    .stat-item i.fa-archive {
        color: #8b5cf6;
    }
    
    .stat-item h4 {
        margin: 0;
        font-size: 1.5rem;
        color: #1f2937;
    }
    
    .stat-item span {
        font-size: 0.875rem;
        color: #6b7280;
    }
    
    .empty-state {
        text-align: center;
        padding: 3rem 1rem;
    }
    
    .empty-icon {
        font-size: 3rem;
        color: #9ca3af;
        margin-bottom: 1rem;
    }
    
    .empty-state h3 {
        color: #374151;
        margin-bottom: 0.5rem;
    }
    
    .empty-state p {
        color: #6b7280;
        max-width: 24rem;
        margin: 0 auto;
    }
    
    .modal {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: rgba(0,0,0,0.5);
        align-items: center;
        justify-content: center;
        z-index: 1000;
        padding: 20px;
    }
    
    .modal-content {
        background: white;
        border-radius: 0.5rem;
        width: 100%;
        max-width: 600px;
        max-height: 90vh;
        overflow: hidden;
        box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1);
        display: flex;
        flex-direction: column;
    }
    
    .modal-lg {
        max-width: 800px;
    }
    
    .modal-header {
        padding: 1.5rem;
        border-bottom: 1px solid #e5e7eb;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-shrink: 0;
    }
    
    .modal-header h3 {
        margin: 0;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }
    
    .modal-close {
        background: none;
        border: none;
        font-size: 1.25rem;
        color: #6b7280;
        cursor: pointer;
        padding: 0.25rem;
    }
    
    .modal-close:hover {
        color: #374151;
    }
    
    .modal-body {
        padding: 1.5rem;
        overflow-y: auto;
        flex: 1;
    }
    
    .modal-footer {
        padding: 1rem 1.5rem;
        border-top: 1px solid #e5e7eb;
        display: flex;
        justify-content: flex-end;
        gap: 0.75rem;
        flex-shrink: 0;
        background: #f9fafb;
    }
    
    .form-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 1rem;
        margin-bottom: 1rem;
    }
    
    .form-group {
        margin-bottom: 1rem;
    }
    
    .form-group.full-width {
        grid-column: 1 / -1;
    }
    
    .form-group label {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin-bottom: 0.5rem;
        font-weight: 500;
        color: #374151;
    }
    
    .form-control {
        width: 100%;
        padding: 0.5rem 0.75rem;
        border: 1px solid #d1d5db;
        border-radius: 0.375rem;
        font-size: 0.875rem;
    }
    
    .form-control:focus {
        outline: none;
        border-color: #3b82f6;
        box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
    }
    
    .form-section {
        margin-top: 1.5rem;
        padding-top: 1.5rem;
        border-top: 1px solid #e5e7eb;
    }
    
    .form-section h4 {
        margin-bottom: 1rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }
    
    .btn {
        padding: 0.625rem 1.25rem;
        border: none;
        border-radius: 0.375rem;
        font-size: 0.875rem;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.2s;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        min-height: 40px;
    }
    
    .btn-primary {
        background: #3b82f6;
        color: white;
    }
    
    .btn-primary:hover {
        background: #2563eb;
    }
    
    .btn-secondary {
        background: #6b7280;
        color: white;
    }
    
    .btn-secondary:hover {
        background: #4b5563;
    }
    
    .btn-outline {
        background: white;
        color: #374151;
        border: 1px solid #d1d5db;
    }
    
    .btn-outline:hover {
        background: #f9fafb;
    }
    
    .btn-success {
        background: #10b981;
        color: white;
    }
    
    .btn-success:hover {
        background: #059669;
    }
    
    .btn-danger {
        background: #ef4444;
        color: white;
    }
    
    .btn-danger:hover {
        background: #dc2626;
    }
    
    .text-center {
        text-align: center;
    }
    
    .text-muted {
        color: #6b7280;
    }
    
    .text-warning {
        color: #f59e0b;
    }
    
    .text-danger {
        color: #ef4444;
    }
    
    .small {
        font-size: 0.75rem;
    }
    
    .d-block {
        display: block;
    }
    
    .flex-space-between {
        display: flex;
        justify-content: space-between;
        align-items: center;
    }
    
    .table-responsive {
        overflow-x: auto;
    }
    
    .data-table {
        width: 100%;
        border-collapse: collapse;
    }
    
    .data-table th {
        background: #f9fafb;
        padding: 0.75rem 1rem;
        text-align: left;
        font-weight: 600;
        color: #374151;
        border-bottom: 1px solid #e5e7eb;
    }
    
    .data-table td {
        padding: 0.75rem 1rem;
        border-bottom: 1px solid #e5e7eb;
    }
    
    .data-table tr:hover {
        background: #f9fafb;
    }
    
    .text-warning {
        color: #f59e0b;
    }
    
    .btn-sm {
        padding: 0.25rem 0.5rem;
        font-size: 0.75rem;
    }
    
    .copy-details {
        padding: 1rem;
    }
    
    .copy-details-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        margin-bottom: 1.5rem;
    }
    
    .copy-details-header h4 {
        margin: 0;
        flex: 1;
    }
    
    .copy-details-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 1rem;
        margin-bottom: 1.5rem;
    }
    
    .copy-details-item {
        padding: 0.75rem;
        background: #f9fafb;
        border-radius: 0.375rem;
    }
    
    .copy-details-item label {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        font-weight: 500;
        color: #374151;
        margin-bottom: 0.25rem;
    }
    
    .copy-details-item p {
        margin: 0;
        color: #6b7280;
    }
    
    .copy-details-section {
        margin-top: 1.5rem;
        padding-top: 1.5rem;
        border-top: 1px solid #e5e7eb;
    }
    
    .copy-details-section h5 {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin-bottom: 1rem;
    }
    
    .badge {
        display: inline-block;
        padding: 0.25rem 0.5rem;
        font-size: 0.75rem;
        font-weight: 600;
        border-radius: 9999px;
    }
    
    .badge-outline {
        background: transparent;
        border: 1px solid #d1d5db;
        color: #374151;
    }
    
    .badge-outline:hover {
        background: #f9fafb;
    }
    
    .copies-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.875rem;
    }
    
    .copies-table th {
        background: #f8fafc;
        padding: 0.75rem;
        text-align: left;
        font-weight: 600;
        color: #374151;
        border-bottom: 1px solid #e5e7eb;
    }
    
    .copies-table td {
        padding: 0.75rem;
        border-bottom: 1px solid #e5e7eb;
        vertical-align: top;
    }
    
    .copy-status {
        display: inline-block;
        padding: 0.25rem 0.5rem;
        border-radius: 0.25rem;
        font-size: 0.75rem;
        font-weight: 600;
    }
    
    .status-available { background: #dcfce7; color: #166534; }
    .status-borrowed { background: #fef3c7; color: #92400e; }
    .status-reserved { background: #e0e7ff; color: #3730a3; }
    .status-lost { background: #fee2e2; color: #991b1b; }
    .status-damaged { background: #f5f5f4; color: #57534e; }
    .status-maintenance { background: #f3e8ff; color: #7c3aed; }
    
    .copy-condition {
        display: inline-block;
        padding: 0.125rem 0.375rem;
        border-radius: 0.125rem;
        font-size: 0.75rem;
    }
    
    .condition-new { background: #f0f9ff; color: #0369a1; }
    .condition-good { background: #f0fdf4; color: #166534; }
    .condition-fair { background: #fefce8; color: #854d0e; }
    .condition-poor { background: #fef2f2; color: #991b1b; }
    .condition-damaged { background: #f5f5f4; color: #57534e; }
    
    .location-badge {
        display: inline-block;
        padding: 0.25rem 0.5rem;
        background: #f8fafc;
        color: #374151;
        border: 1px solid #e5e7eb;
        border-radius: 0.25rem;
        font-size: 0.75rem;
        font-family: monospace;
    }
    
    .loading {
        text-align: center;
        padding: 2rem;
        color: #6b7280;
    }
    
    .book-details {
        padding: 1rem;
    }
    
    .book-details-header {
        display: flex;
        gap: 1.5rem;
        margin-bottom: 1.5rem;
    }
    
    .book-details-cover {
        flex-shrink: 0;
        width: 160px;
        height: 240px;
        border-radius: 8px;
        overflow: hidden;
        box-shadow: 0 4px 6px rgba(0,0,0,0.1);
    }
    
    .book-details-cover img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }
    
    .book-details-info {
        flex: 1;
    }
    
    .book-details-info h4 {
        margin: 0 0 0.5rem 0;
        font-size: 1.5rem;
        color: #1f2937;
    }
    
    .book-details-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 1rem;
        margin-bottom: 1rem;
    }
    
    .book-details-meta-item {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        color: #6b7280;
        font-size: 0.875rem;
    }
    
    .book-details-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 1rem;
        margin-bottom: 1.5rem;
    }
    
    .book-details-item {
        padding: 0.75rem;
        background: #f9fafb;
        border-radius: 0.375rem;
    }
    
    .book-details-item label {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        font-weight: 500;
        color: #374151;
        margin-bottom: 0.25rem;
    }
    
    .book-details-item p {
        margin: 0;
        color: #6b7280;
    }
    
    .book-details-section {
        margin-top: 1.5rem;
        padding-top: 1.5rem;
        border-top: 1px solid #e5e7eb;
    }
    
    .book-details-section h5 {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin-bottom: 1rem;
    }
    
    .book-details-footer {
        margin-top: 1.5rem;
        padding-top: 1rem;
        border-top: 1px solid #e5e7eb;
    }
    
    .modal-footer {
        position: relative;
        z-index: 10;
    }
    
    .modal-footer .btn {
        position: relative;
        z-index: 11;
    }
    
    @media (max-width: 1024px) {
        .filter-row {
            grid-template-columns: 1fr 1fr;
        }
        
        .summary-stats {
            grid-template-columns: repeat(2, 1fr);
        }
        
        .archive-stats-summary {
            grid-template-columns: repeat(2, 1fr);
        }
        
        .book-details-grid {
            grid-template-columns: 1fr;
        }
        
        .book-details-header {
            flex-direction: column;
        }
        
        .book-details-cover {
            width: 100%;
            height: 300px;
        }
        
        .slot-details {
            grid-template-columns: 1fr;
        }
        
        .request-details-grid {
            grid-template-columns: 1fr;
        }
        
        .archive-details-grid {
            grid-template-columns: 1fr;
        }
        
        .tabs {
            flex-wrap: wrap;
        }
        
        .tab-link {
            flex: 1;
            min-width: 120px;
            text-align: center;
            justify-content: center;
        }
    }
    
    @media (max-width: 768px) {
        .filter-row {
            grid-template-columns: 1fr;
        }
        
        .form-grid {
            grid-template-columns: 1fr;
        }
        
        .modal-content {
            width: 95%;
            margin: 1rem;
        }
        
        .pagination-controls {
            flex-direction: column;
            gap: 0.5rem;
        }
        
        .summary-stats {
            grid-template-columns: 1fr;
        }
        
        .archive-stats-summary {
            grid-template-columns: 1fr;
        }
        
        .action-buttons {
            flex-wrap: wrap;
        }
        
        .cover-image-section {
            flex-direction: column;
            align-items: center;
            text-align: center;
        }
        
        .book-details-cover {
            width: 100%;
            max-width: 200px;
            margin: 0 auto;
        }
        
        .request-details-header {
            flex-direction: column;
            align-items: flex-start;
            gap: 1rem;
        }
        
        .archive-details-header {
            flex-direction: column;
            align-items: flex-start;
            gap: 1rem;
        }
        
        .tabs {
            flex-direction: column;
        }
        
        .tab-link {
            width: 100%;
            text-align: left;
            justify-content: flex-start;
        }
        
        .header-actions {
            flex-direction: column;
            width: 100%;
        }
        
        .header-actions .btn {
            width: 100%;
            margin-right: 0 !important;
            margin-bottom: 0.5rem;
        }
    }
</style>

<script>
// Tab Functions
function openTab(evt, tabName) {
    // Hide all tab contents
    const tabcontents = document.getElementsByClassName("tab-content");
    for (let i = 0; i < tabcontents.length; i++) {
        tabcontents[i].classList.remove("active");
    }
    
    // Remove active class from all tab links
    const tablinks = document.getElementsByClassName("tab-link");
    for (let i = 0; i < tablinks.length; i++) {
        tablinks[i].classList.remove("active");
    }
    
    // Show the current tab and add active class
    document.getElementById(tabName).classList.add("active");
    evt.currentTarget.classList.add("active");
    
    // Update URL parameter
    const url = new URL(window.location);
    url.searchParams.set('tab', tabName);
    window.history.pushState({}, '', url);
    
    // Load AI recommendations if AI tab is opened
    if (tabName === 'ai-tab') {
        loadAIRecommendations();
    }
}

// Check if tab parameter exists in URL on page load
document.addEventListener('DOMContentLoaded', function() {
    const urlParams = new URLSearchParams(window.location.search);
    const tabParam = urlParams.get('tab');
    const defaultTab = 'books-tab';
    
    if (tabParam && document.getElementById(tabParam)) {
        // Find the tab button and simulate click
        const tabButtons = document.querySelectorAll('.tab-link');
        for (let btn of tabButtons) {
            if (btn.onclick && btn.onclick.toString().includes(tabParam)) {
                btn.click();
                break;
            }
        }
    } else {
        // Default to books tab
        document.getElementById(defaultTab).classList.add('active');
        document.querySelector(`[onclick*="${defaultTab}"]`).classList.add('active');
    }
});

// Generate Books Excel Function
async function generateBooksExcel() {
    try {
        // Show loading state
        const btn = document.getElementById('btnGenerateBooks');
        const originalText = btn.innerHTML;
        btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Generating...';
        btn.disabled = true;
        
        // Get current filters
        const category = document.getElementById('category').value;
        const search = document.getElementById('search').value;
        const status = document.getElementById('status').value;
        
        // Build query string
        let queryParams = new URLSearchParams();
        if (category) queryParams.append('category', category);
        if (search) queryParams.append('search', search);
        if (status) queryParams.append('status', status);
        
        // Fetch all books for export (no pagination)
        const response = await fetch(`../api/books_export.php?${queryParams.toString()}`);
        
        if (!response.ok) {
            throw new Error('Failed to generate books list');
        }
        
        // Get the blob from response
        const blob = await response.blob();
        
        // Create download link
        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `books_export_${new Date().toISOString().split('T')[0]}.xlsx`;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        window.URL.revokeObjectURL(url);
        
        // Reset button state
        btn.innerHTML = originalText;
        btn.disabled = false;
        
    } catch (error) {
        alert('Error generating books: ' + error.message);
        // Reset button state
        const btn = document.getElementById('btnGenerateBooks');
        btn.innerHTML = '<i class="fa fa-file-excel-o"></i> Generate Books';
        btn.disabled = false;
    }
}

// Refresh Archive List
function refreshArchiveList() {
    window.location.href = 'manage_books.php?tab=archive-tab';
}

// View Archived Book Details
async function viewArchivedBook(archiveId) {
    try {
        document.getElementById('archiveDetailsContent').innerHTML = '<div class="loading">Loading archived book details...</div>';
        document.getElementById('viewArchiveModalTitle').innerHTML = '<i class="fa fa-archive"></i> Loading...';
        document.getElementById('viewArchiveModal').style.display = 'flex';
        
       const csrf = sessionStorage.getItem('csrf') || '';
const response = await fetch(`../api/books_archive.php?action=view&id=${archiveId}`, {
    headers: {
        'X-CSRF-Token': csrf
    }
});

if (!response.ok) {
    const errorText = await response.text();
    console.error('API Error Response:', errorText);
    throw new Error('Failed to fetch archived book details');
}

const archive = await response.json();
        
        // Format dates
        const deletedDate = new Date(archive.deleted_at).toLocaleDateString('en-US', {
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
        
        const restoredDate = archive.restored_at ? new Date(archive.restored_at).toLocaleDateString('en-US', {
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        }) : null;
        
        // Check for cover image
        const cover_image = archive.cover_image_cache || archive.cover_image || null;
        const cover_url = cover_image ? '../uploads/covers/' + escapeHtml(cover_image) : '../assets/images/default-book-cover.jpg';
        
        // Format price
        const price = archive.price || 0;
        const formatted_price = price > 0 ? '₱' + parseFloat(price).toFixed(2) : '₱0.00';
        
        // Create HTML content
        let html = `
            <div class="archive-details">
                <div class="archive-details-header">
                    <div class="book-details-header" style="margin-bottom: 0;">
                        <div class="book-details-cover" style="width: 120px; height: 180px;">
                            <img src="${cover_url}" 
                                 alt="${escapeHtml(archive.title)}" 
                                 onerror="this.src='../assets/images/default-book-cover.jpg'">
                        </div>
                        <div class="book-details-info">
                            <h4>${escapeHtml(archive.title)}</h4>
                            <div class="book-details-meta">
                                <div class="book-details-meta-item">
                                    <i class="fa fa-user"></i>
                                    <span>${escapeHtml(archive.author)}</span>
                                </div>
                                <div class="book-details-meta-item">
                                    <i class="fa fa-money"></i>
                                    <span class="price-badge">${formatted_price}</span>
                                </div>
                                ${archive.year_published ? `
                                    <div class="book-details-meta-item">
                                        <i class="fa fa-calendar"></i>
                                        <span>${archive.year_published}</span>
                                    </div>
                                ` : ''}
                            </div>
                        </div>
                    </div>
                    <span class="request-status-badge ${archive.archive_status === 'deleted' ? 'status-pending' : 'status-completed'}">
                        ${archive.archive_status === 'deleted' ? 'Pending Restore' : 'Restored'}
                    </span>
                </div>
                
                <div class="archive-details-grid">
                    <div class="archive-details-item">
                        <label><i class="fa fa-hashtag"></i> Original ID</label>
                        <p>#${archive.original_book_id || 'N/A'}</p>
                    </div>
                    
                    ${archive.isbn ? `
                        <div class="archive-details-item">
                            <label><i class="fa fa-barcode"></i> ISBN</label>
                            <p>${escapeHtml(archive.isbn)}</p>
                        </div>
                    ` : ''}
                    
                    ${archive.category ? `
                        <div class="archive-details-item">
                            <label><i class="fa fa-tag"></i> Category</label>
                            <p>${escapeHtml(archive.category)}</p>
                        </div>
                    ` : ''}
                    
                    ${archive.publisher ? `
                        <div class="archive-details-item">
                            <label><i class="fa fa-building"></i> Publisher</label>
                            <p>${escapeHtml(archive.publisher)}</p>
                        </div>
                    ` : ''}
                    
                    <div class="archive-details-item">
                        <label><i class="fa fa-copy"></i> Copies at Deletion</label>
                        <p>Total: ${archive.copies_count || archive.total_copies_at_deletion || 0} | Available: ${archive.available_copies_count || archive.available_copies_at_deletion || 0}</p>
                    </div>
                </div>
                
                ${archive.description ? `
                    <div class="archive-details-section">
                        <h5><i class="fa fa-align-left"></i> Description</h5>
                        <div class="archive-description">
                            ${escapeHtml(archive.description).replace(/\n/g, '<br>')}
                        </div>
                    </div>
                ` : ''}
                
                <!-- ARCHIVED COPIES SECTION -->
                ${archive.copies && archive.copies.length > 0 ? `
                <div class="archive-details-section">
                    <h5><i class="fa fa-copy"></i> Archived Copies (${archive.copies.length})</h5>
                    <div class="table-responsive">
                        <table class="copies-table">
                            <thead>
                                <tr>
                                    <th>Copy #</th>
                                    <th>Barcode</th>
                                    <th>Status (at deletion)</th>
                                    <th>Condition</th>
                                    <th>Location</th>
                                    <th>Notes</th>
                                </tr>
                            </thead>
                            <tbody>
                ` : ''}
                
                ${archive.copies && archive.copies.length > 0 ? archive.copies.map(copy => {
                    const location = copy.current_section ? 
                        `${copy.current_section}-${copy.current_shelf}-${copy.current_row}-${copy.current_slot}` : 
                        'Not set';
                    const statusClass = `status-${copy.status || 'available'}`;
                    const conditionClass = `condition-${copy.book_condition || 'good'}`;
                    
                    return `
                        <tr>
                            <td><strong>${escapeHtml(copy.copy_number || '')}</strong></td>
                            <td>${escapeHtml(copy.barcode || '-')}</td>
                            <td><span class="copy-status ${statusClass}">${escapeHtml(copy.status || 'available')}</span></td>
                            <td><span class="copy-condition ${conditionClass}">${escapeHtml(copy.book_condition || 'good')}</span></td>
                            <td><span class="location-badge">${location}</span></td>
                            <td>${escapeHtml(copy.notes ? copy.notes.substring(0, 30) + (copy.notes.length > 30 ? '...' : '') : '-')}</td>
                        </tr>
                    `;
                }).join('') : ''}
                
                ${archive.copies && archive.copies.length > 0 ? `
                            </tbody>
                        </table>
                    </div>
                </div>
                ` : ''}
                
                <div class="archive-details-section">
                    <h5><i class="fa fa-info-circle"></i> Archive Information</h5>
                    <div class="archive-details-grid">
                        <div class="archive-details-item">
                            <label><i class="fa fa-calendar-times"></i> Deleted At</label>
                            <p>${deletedDate}</p>
                        </div>
                        
                        <div class="archive-details-item">
                            <label><i class="fa fa-user"></i> Deleted By</label>
                            <p>${escapeHtml(archive.deleted_by_name || 'Unknown')}</p>
                        </div>
                        
                        ${archive.deletion_reason ? `
                            <div class="archive-details-item" style="grid-column: 1 / -1;">
                                <label><i class="fa fa-comment"></i> Deletion Reason</label>
                                <div class="archive-description" style="margin-top: 0.5rem;">
                                    ${escapeHtml(archive.deletion_reason).replace(/\n/g, '<br>')}
                                </div>
                            </div>
                        ` : ''}
                        
                        ${archive.restored_at ? `
                            <div class="archive-details-item">
                                <label><i class="fa fa-calendar-check"></i> Restored At</label>
                                <p>${restoredDate}</p>
                            </div>
                            
                            <div class="archive-details-item">
                                <label><i class="fa fa-user"></i> Restored By</label>
                                <p>${escapeHtml(archive.restored_by_name || 'Unknown')}</p>
                            </div>
                            
                            ${archive.restoration_notes ? `
                                <div class="archive-details-item" style="grid-column: 1 / -1;">
                                    <label><i class="fa fa-sticky-note"></i> Restoration Notes</label>
                                    <div class="archive-description" style="margin-top: 0.5rem;">
                                        ${escapeHtml(archive.restoration_notes).replace(/\n/g, '<br>')}
                                    </div>
                                </div>
                            ` : ''}
                        ` : ''}
                    </div>
                </div>
            </div>
        `;
        
        document.getElementById('archiveDetailsContent').innerHTML = html;
        document.getElementById('viewArchiveModalTitle').innerHTML = `<i class="fa fa-archive"></i> Archived: ${escapeHtml(archive.title)}`;
        
    } catch (error) {
        document.getElementById('archiveDetailsContent').innerHTML = `
            <div class="error-state">
                <p>Error loading archived book details: ${escapeHtml(error.message)}</p>
            </div>
        `;
    }
}
// Close View Archive Modal
function closeViewArchiveModal() {
    document.getElementById('viewArchiveModal').style.display = 'none';
    document.getElementById('archiveDetailsContent').innerHTML = '<div class="loading">Loading archived book details...</div>';
}

// Show Archive Reason Modal
function showArchiveReasonModal(bookId, bookTitle) {
    document.getElementById('archiveBookId').value = bookId;
    document.getElementById('archiveReason').value = '';
    document.getElementById('archiveReasonModalTitle').innerHTML = `<i class="fa fa-archive"></i> Archive: ${escapeHtml(bookTitle)}`;
    document.getElementById('archiveReasonModal').style.display = 'flex';
}

// Close Archive Reason Modal
function closeArchiveReasonModal() {
    document.getElementById('archiveReasonModal').style.display = 'none';
    document.getElementById('archiveReason').value = '';
}

// Archive Book
async function archiveBook() {
    const bookId = document.getElementById('archiveBookId').value;
    const reason = document.getElementById('archiveReason').value.trim();
    
    if (!reason) {
        alert('Please provide a reason for archiving this book.');
        return;
    }
    
    if (!confirm('Are you sure you want to archive this book? It will be moved to the archive and removed from the active catalogue.')) {
        return;
    }
    
    // Set deletion reason in session variable for the trigger
    try {
        const csrf = sessionStorage.getItem('csrf') || '';
        
        // First, set the deletion reason
        await fetch('../api/session_vars.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf
            },
            body: JSON.stringify({
                key: 'deletion_reason',
                value: reason
            })
        });
        
        // Then delete the book
        const response = await fetch(`../api/dispatch.php?resource=books&id=${bookId}`, {
            method: 'DELETE',
            headers: {
                'X-CSRF-Token': csrf
            }
        });
        
        if (!response.ok) {
            const error = await response.json();
            throw new Error(error.error || 'Archive failed');
        }
        
        alert('Book archived successfully!');
        closeArchiveReasonModal();
        window.location.reload();
        
    } catch (error) {
        alert('Error archiving book: ' + error.message);
    }
}

// Show Restore Modal
function showRestoreModal(archiveId, bookTitle) {
    document.getElementById('restoreArchiveId').value = archiveId;
    document.getElementById('restoreNotes').value = '';
    document.getElementById('restoreModalTitle').innerHTML = `<i class="fa fa-refresh"></i> Restore: ${escapeHtml(bookTitle)}`;
    document.getElementById('restoreModal').style.display = 'flex';
}

// Close Restore Modal
function closeRestoreModal() {
    document.getElementById('restoreModal').style.display = 'none';
    document.getElementById('restoreNotes').value = '';
}

// Restore Book
async function restoreBook() {
    const archiveId = document.getElementById('restoreArchiveId').value;
    const notes = document.getElementById('restoreNotes').value.trim();
    
    if (!confirm('Restore this book to the active catalogue?')) {
        return;
    }
    
    try {
        const csrf = sessionStorage.getItem('csrf') || '';
        const response = await fetch('../api/books_archive.php?action=restore', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf
            },
            body: JSON.stringify({
                archive_id: archiveId,
                notes: notes
            })
        });
        
        if (!response.ok) {
            const error = await response.json();
            throw new Error(error.error || 'Restore failed');
        }
        
        const result = await response.json();
        alert(`Book restored successfully!\n${result.result || ''}`);
        closeRestoreModal();
        window.location.reload();
        
    } catch (error) {
        alert('Error restoring book: ' + error.message);
    }
}

// New Functions for Book Requests
function showRequestBookModal() {
    document.getElementById('requestBookModal').style.display = 'flex';
    resetRequestForm();
}

function closeRequestBookModal() {
    document.getElementById('requestBookModal').style.display = 'none';
    resetRequestForm();
}

function resetRequestForm() {
    document.getElementById('requestBookForm').reset();
    document.getElementById('requestPrice').value = '0.00';
    document.getElementById('requestCopies').value = '5';
}

// Modal Functions (existing)
function showModal() {
    document.getElementById('bookModal').style.display = 'flex';
    resetForm();
}

function closeModal() {
    document.getElementById('bookModal').style.display = 'none';
    resetForm();
}

function resetForm() {
    document.getElementById('bookForm').reset();
    document.getElementById('bookId').value = '';
    document.getElementById('existingCoverImage').value = '';
    document.getElementById('bookCategoryCustom').value = '';
    document.getElementById('bookPrice').value = '0.00';
    document.getElementById('coverPreview').src = '../assets/images/default-book-cover.jpg';
    document.getElementById('coverError').style.display = 'none';
    document.getElementById('bookModalTitle').innerHTML = '<i class="fa fa-edit"></i><span>Edit Book</span>';
}

function showCopiesModal(bookId, bookTitle) {
    document.getElementById('copyBookId').value = bookId;
    document.getElementById('copyBookTitle').value = bookTitle;
    document.getElementById('copiesModalTitle').innerHTML = `<i class="fa fa-copy"></i> Add Copies to "${escapeHtml(bookTitle)}"`;
    document.getElementById('copiesModal').style.display = 'flex';
}

function closeCopiesModal() {
    document.getElementById('copiesModal').style.display = 'none';
    document.getElementById('copiesForm').reset();
}

function closeViewModal() {
    document.getElementById('viewModal').style.display = 'none';
}

function closeViewCopiesModal() {
    document.getElementById('viewCopiesModal').style.display = 'none';
}

function showCopyDetailsModal() {
    document.getElementById('copyDetailsModal').style.display = 'flex';
}

function closeCopyDetailsModal() {
    document.getElementById('copyDetailsModal').style.display = 'none';
}

function showEditCopyModal() {
    document.getElementById('editCopyModal').style.display = 'flex';
}

function closeEditCopyModal() {
    document.getElementById('editCopyModal').style.display = 'none';
    // Reset slot status
    document.getElementById('slotStatus').style.display = 'none';
    document.getElementById('slotStatus').textContent = '';
}

function showSlotOccupancyModal() {
    document.getElementById('slotOccupancyModal').style.display = 'flex';
}

function closeSlotOccupancyModal() {
    document.getElementById('slotOccupancyModal').style.display = 'none';
}

// Check slot availability in edit copy modal
async function checkSlotAvailability() {
    const section = document.getElementById('editSection').value;
    const shelf = document.getElementById('editShelf').value;
    const row = document.getElementById('editRow').value;
    const slot = document.getElementById('editSlot').value;
    const slotStatus = document.getElementById('slotStatus');
    
    if (!section || !shelf || !row || !slot) {
        slotStatus.style.display = 'none';
        return;
    }
    
    // Show checking status
    slotStatus.style.display = 'block';
    slotStatus.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Checking slot availability...';
    slotStatus.className = 'small mt-1 slot-checking';
    
    try {
        // Check if slot is occupied
        const response = await fetch(`../api/ai_recommendations.php?action=check_slot&section=${section}&shelf=${shelf}&row=${row}&slot=${slot}`);
        if (!response.ok) throw new Error('Failed to check slot');
        
        const result = await response.json();
        
        if (result.occupied) {
            slotStatus.innerHTML = `<i class="fa fa-times-circle"></i> Slot occupied by: <strong>${escapeHtml(result.book_title)}</strong>`;
            slotStatus.className = 'small mt-1 slot-occupied';
        } else {
            slotStatus.innerHTML = '<i class="fa fa-check-circle"></i> Slot available';
            slotStatus.className = 'small mt-1 slot-available';
        }
        
    } catch (error) {
        slotStatus.innerHTML = `<i class="fa fa-exclamation-circle"></i> Unable to check slot: ${escapeHtml(error.message)}`;
        slotStatus.className = 'small mt-1 slot-checking';
    }
}

// Cover image preview
function previewCover(event) {
    const input = event.target;
    const preview = document.getElementById('coverPreview');
    const errorDiv = document.getElementById('coverError');
    
    if (input.files && input.files[0]) {
        const file = input.files[0];
        const maxSize = 2 * 1024 * 1024; // 2MB
        const allowedTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif'];
        
        // Validate file type
        if (!allowedTypes.includes(file.type)) {
            errorDiv.textContent = 'Invalid file type. Please upload JPG, PNG, WebP or GIF.';
            errorDiv.style.display = 'block';
            input.value = '';
            preview.src = '../assets/images/default-book-cover.jpg';
            return;
        }
        
        // Validate file size
        if (file.size > maxSize) {
            errorDiv.textContent = 'File size too large. Maximum size is 2MB.';
            errorDiv.style.display = 'block';
            input.value = '';
            preview.src = '../assets/images/default-book-cover.jpg';
            return;
        }
        
        errorDiv.style.display = 'none';
        
        const reader = new FileReader();
        reader.onload = function(e) {
            preview.src = e.target.result;
        };
        reader.readAsDataURL(file);
    }
}

// Load AI recommendations
async function loadAIRecommendations() {
    try {
        const response = await fetch('../api/ai_recommendations.php?action=recommend');
        if (!response.ok) throw new Error('Failed to load AI recommendations');
        
        const recommendations = await response.json();
        
        let html = '';
        if (!recommendations || recommendations.length === 0) {
            html = '<div class="empty-state"><p>No AI recommendations needed - all books have locations!</p></div>';
        } else {
            html = `
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Book</th>
                                <th>Recommended Location</th>
                                <th>Category</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
            `;
            
            recommendations.forEach(rec => {
                const locationOccupied = rec.location_occupied || false;
                const locationStatus = locationOccupied ? 
                    '<span class="badge badge-warning">Occupied - AI will find alternative</span>' :
                    '<span class="badge badge-success">Available</span>';
                
                html += `
                    <tr>
                        <td>
                            <strong>${escapeHtml(rec.title)}</strong><br>
                            <small>${escapeHtml(rec.author)}</small>
                        </td>
                        <td>
                            <span class="location-badge">
                                ${rec.ai_location || 'Not set'}
                            </span><br>
                            ${locationStatus}
                        </td>
                        <td>${rec.category_name || 'Uncategorized'}</td>
                        <td>
                            <span class="badge badge-warning">
                                <i class="fa fa-robot"></i> AI Recommended
                            </span>
                        </td>
                        <td>
                            <button class="btn btn-sm btn-primary" onclick="applyBookLocation(${rec.book_id})">
                                <i class="fa fa-check"></i> Apply AI
                            </button>
                            <button class="btn btn-sm btn-outline" onclick="showSlotOccupancyForBook(${rec.book_id})">
                                <i class="fa fa-map"></i> Check Slots
                            </button>
                        </td>
                    </tr>
                `;
            });
            
            html += `</tbody></table></div>`;
        }
        
        document.getElementById('aiRecommendations').innerHTML = html;
        document.getElementById('aiRecommendationCount').textContent = recommendations?.length || 0;
        document.getElementById('aiRecommendationCountTab').textContent = recommendations?.length || 0;
        
    } catch (error) {
        console.error('Error loading AI recommendations:', error);
        document.getElementById('aiRecommendations').innerHTML = 
            `<div class="error">Error loading recommendations: ${escapeHtml(error.message)}</div>`;
    }
}

// Show slot occupancy for a specific book
async function showSlotOccupancyForBook(bookId) {
    try {
        // Get book details
        const bookResponse = await fetch(`../api/dispatch.php?resource=books&id=${bookId}`);
        if (!bookResponse.ok) throw new Error('Failed to fetch book details');
        const book = await bookResponse.json();
        
        // Get AI recommendation
        const aiResponse = await fetch(`../api/ai_recommendations.php?action=recommend&book_id=${bookId}`);
        if (!aiResponse.ok) throw new Error('Failed to fetch AI recommendation');
        const aiRec = await aiResponse.json();
        
        // Get all occupied slots in the recommended section
        const section = aiRec.default_section || 'A';
        const slotsResponse = await fetch(`../api/ai_recommendations.php?action=search_location&section=${section}`);
        if (!slotsResponse.ok) throw new Error('Failed to fetch slot data');
        const occupiedSlots = await slotsResponse.json();
        
        // Get library map config for this section
        const config = <?= json_encode($library_map) ?>.find(c => c.section === section) || {
            shelf_count: 5,
            rows_per_shelf: 6,
            slots_per_row: 12
        };
        
        // Create slot table
        let html = `
            <div class="slot-info">
                <h5><i class="fa fa-book"></i> ${escapeHtml(book.title)}</h5>
                <p>AI Recommended Location: <strong>${aiRec.ai_location || 'Not set'}</strong></p>
                <div class="slot-details">
                    <div class="slot-details-item">
                        <label><i class="fa fa-map-marker"></i> Section:</label>
                        <p>${section}</p>
                    </div>
                    <div class="slot-details-item">
                        <label><i class="fa fa-layer-group"></i> Shelves:</label>
                        <p>${config.shelf_count}</p>
                    </div>
                    <div class="slot-details-item">
                        <label><i class="fa fa-grip-lines"></i> Rows per Shelf:</label>
                        <p>${config.rows_per_shelf}</p>
                    </div>
                    <div class="slot-details-item">
                        <label><i class="fa fa-box-open"></i> Slots per Row:</label>
                        <p>${config.slots_per_row}</p>
                    </div>
                </div>
            </div>
            
            <div class="mt-2">
                <h5>Slot Occupancy Map</h5>
                <p class="text-muted small">Green = Available, Red = Occupied, Blue = AI Recommended Slot</p>
            </div>
            
            <div class="table-responsive">
                <table class="slot-table">
                    <thead>
                        <tr>
                            <th>Shelf</th>
                            <th>Row</th>
        `;
        
        // Create slot headers (1-12)
        for (let slot = 1; slot <= config.slots_per_row; slot++) {
            html += `<th>${slot}</th>`;
        }
        
        html += `</tr></thead><tbody>`;
        
        // Create table rows for each shelf and row
        for (let shelf = 1; shelf <= config.shelf_count; shelf++) {
            for (let row = 1; row <= config.rows_per_shelf; row++) {
                html += `<tr>`;
                if (row === 1) {
                    html += `<td rowspan="${config.rows_per_shelf}" style="vertical-align: middle;">Shelf ${shelf}</td>`;
                }
                html += `<td>Row ${row}</td>`;
                
                for (let slot = 1; slot <= config.slots_per_row; slot++) {
                    const isRecommended = (shelf == aiRec.shelf_recommendation && 
                                          row == aiRec.row_recommendation && 
                                          slot == aiRec.slot_recommendation);
                    
                    // Check if slot is occupied
                    const occupiedSlot = occupiedSlots.find(s => 
                        s.section === section && 
                        s.shelf == shelf && 
                        s.row_number == row && 
                        s.slot == slot
                    );
                    
                    let slotClass = 'slot-empty';
                    let slotTitle = `Shelf ${shelf}, Row ${row}, Slot ${slot}: Available`;
                    
                    if (occupiedSlot) {
                        slotClass = 'slot-occupied-book';
                        slotTitle = `Shelf ${shelf}, Row ${row}, Slot ${slot}: Occupied by ${occupiedSlot.title}`;
                    }
                    
                    if (isRecommended) {
                        slotClass = 'slot-selected';
                        slotTitle = `Shelf ${shelf}, Row ${row}, Slot ${slot}: AI Recommended Location`;
                    }
                    
                    html += `<td class="${slotClass}" title="${slotTitle}">`;
                    
                    if (occupiedSlot) {
                        html += `<i class="fa fa-book"></i>`;
                    } else if (isRecommended) {
                        html += `<i class="fa fa-robot"></i>`;
                    } else {
                        html += `&nbsp;`;
                    }
                    
                    html += `</td>`;
                }
                
                html += `</tr>`;
            }
        }
        
        html += `</tbody></table></div>`;
        
        // Add occupied slots list
        const occupiedInSection = occupiedSlots.filter(s => s.section === section);
        if (occupiedInSection.length > 0) {
            html += `
                <div class="slot-info mt-2">
                    <h5><i class="fa fa-exclamation-triangle"></i> Occupied Slots in Section ${section}</h5>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Location</th>
                                    <th>Book</th>
                                    <th>Author</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
            `;
            
            occupiedInSection.forEach(slot => {
                html += `
                    <tr>
                        <td>${slot.section}-${slot.shelf}-${slot.row_number}-${slot.slot}</td>
                        <td>${escapeHtml(slot.title)}</td>
                        <td>${escapeHtml(slot.author)}</td>
                        <td><span class="copy-status status-${slot.status}">${slot.status}</span></td>
                    </tr>
                `;
            });
            
            html += `</tbody></table></div></div>`;
        }
        
        document.getElementById('slotOccupancyContent').innerHTML = html;
        showSlotOccupancyModal();
        
    } catch (error) {
        document.getElementById('slotOccupancyContent').innerHTML = 
            `<div class="error">Error loading slot occupancy: ${escapeHtml(error.message)}</div>`;
        showSlotOccupancyModal();
    }
}

// Apply AI location to a book
async function applyBookLocation(bookId) {
    try {
        // Get AI recommendation for this book
        const response = await fetch(`../api/ai_recommendations.php?action=recommend&book_id=${bookId}`);
        if (!response.ok) throw new Error('Failed to get recommendation');
        
        const recommendation = await response.json();
        
        if (!recommendation.ai_location) {
            alert('No AI recommendation available for this book');
            return;
        }
        
        if (confirm(`Apply AI recommendation: ${recommendation.ai_location}?\n\nThis will place the book in the recommended location or find a nearby available slot if occupied.`)) {
            // Get all copies of this book
            const copiesResponse = await fetch(`../api/book_copies.php?book_id=${bookId}`);
            if (!copiesResponse.ok) throw new Error('Failed to fetch copies');
            
            const copies = await copiesResponse.json();
            
            const csrf = sessionStorage.getItem('csrf') || '';
            let applied = 0;
            let errors = 0;
            
            for (const copy of copies) {
                if (!copy.current_section && copy.status === 'available') {
                    try {
                        const locationResponse = await fetch('../api/ai_recommendations.php', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-Token': csrf
                            },
                            body: JSON.stringify({
                                copy_id: copy.id,
                                section: recommendation.default_section || 'A',
                                shelf: recommendation.shelf_recommendation || 1,
                                row: recommendation.row_recommendation || 1,
                                slot: recommendation.slot_recommendation || 1
                            })
                        });
                        
                        if (locationResponse.ok) {
                            applied++;
                        } else {
                            errors++;
                            console.error('Failed to apply location for copy', copy.id);
                        }
                    } catch (error) {
                        errors++;
                        console.error('Error applying location:', error);
                    }
                }
            }
            
            if (applied > 0) {
                alert(`Successfully applied locations to ${applied} copies${errors > 0 ? ` (${errors} failed)` : ''}`);
                loadAIRecommendations(); // Refresh the list
            } else {
                alert(`No copies were updated. Make sure the book has available copies without locations.`);
            }
        }
        
    } catch (error) {
        alert('Error applying location: ' + error.message);
    }
}

// Show book copies
async function showCopies(bookId) {
    try {
        // Show loading
        document.getElementById('copiesContent').innerHTML = '<div class="loading">Loading copies...</div>';
        document.getElementById('viewCopiesModalTitle').innerHTML = '<i class="fa fa-copy"></i> Loading copies...';
        document.getElementById('viewCopiesModal').style.display = 'flex';
        
        // Fetch book details
        const bookResponse = await fetch(`../api/dispatch.php?resource=books&id=${bookId}`);
        if (!bookResponse.ok) throw new Error('Failed to fetch book details');
        const book = await bookResponse.json();
        
        // Fetch copies
        const copiesResponse = await fetch(`../api/book_copies.php?book_id=${bookId}`);
        if (!copiesResponse.ok) throw new Error('Failed to fetch copies');
        const copies = await copiesResponse.json();
        
        // Create HTML content
        let html = `
            <div class="book-header">
                <h4>${escapeHtml(book.title)}</h4>
                <p class="text-muted">by ${escapeHtml(book.author)}</p>
                <p class="text-muted"><strong>Price:</strong> ₱${parseFloat(book.price || 0).toFixed(2)}</p>
            </div>
        `;
        
        if (!copies || copies.length === 0) {
            html += `<div class="empty-state">
                        <p>No copies found for this book.</p>
                     </div>`;
        } else {
            html += `
                <div class="table-responsive">
                    <table class="copies-table">
                        <thead>
                            <tr>
                                <th>Copy #</th>
                                <th>Barcode</th>
                                <th>Status</th>
                                <th>Condition</th>
                                <th>Location</th>
                                <th>Notes</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>`;
            
            copies.forEach(copy => {
                const statusClass = `status-${copy.status}`;
                const conditionClass = `condition-${copy.book_condition}`;
                const location = copy.current_section ? 
                    `${copy.current_section}-${copy.current_shelf}-${copy.current_row}-${copy.current_slot}` : 
                    'Not set';
                
                html += `
                    <tr>
                        <td><strong>${escapeHtml(copy.copy_number)}</strong></td>
                        <td>${copy.barcode ? escapeHtml(copy.barcode) : '-'}</td>
                        <td><span class="copy-status ${statusClass}">${copy.status}</span></td>
                        <td><span class="copy-condition ${conditionClass}">${copy.book_condition}</span></td>
                        <td><span class="location-badge">${location}</span></td>
                        <td>${copy.notes ? escapeHtml(copy.notes.substring(0, 30) + (copy.notes.length > 30 ? '...' : '')) : '-'}</td>
                        <td>
                            <button class="btn-icon btn-view" onclick="viewCopyDetails(${copy.id})" title="View Details">
                                <i class="fa fa-eye"></i>
                            </button>
                            <button class="btn-icon btn-edit" onclick="editCopy(${copy.id})" title="Edit Copy">
                                <i class="fa fa-pencil"></i>
                            </button>
                        </td>
                    </tr>`;
            });
            
            html += `</tbody></table></div>`;
            
            // Add AI location button if book has no location
            const hasNoLocation = copies.some(copy => !copy.current_section);
            if (hasNoLocation) {
                html += `
                    <div class="mt-2">
                        <button class="btn btn-sm btn-primary" onclick="applyBookLocation(${bookId})">
                            <i class="fa fa-robot"></i> Apply AI Location Recommendation
                        </button>
                    </div>
                `;
            }
        }
        
        document.getElementById('copiesContent').innerHTML = html;
        document.getElementById('viewCopiesModalTitle').innerHTML = `<i class="fa fa-copy"></i> Copies of "${escapeHtml(book.title)}"`;
        
    } catch (error) {
        document.getElementById('copiesContent').innerHTML = `
            <div class="error-state">
                <p>Error loading copies: ${escapeHtml(error.message)}</p>
            </div>`;
    }
}

// View copy details
async function viewCopyDetails(copyId) {
    try {
        const response = await fetch(`../api/book_copies_single.php?copy_id=${copyId}`);
        if (!response.ok) throw new Error('Failed to fetch copy details');
        
        const copy = await response.json();
        
        // Fetch book details
        const bookResponse = await fetch(`../api/dispatch.php?resource=books&id=${copy.book_id}`);
        const book = await bookResponse.json();
        
        const location = copy.current_section ? 
            `${copy.current_section}-${copy.current_shelf}-${copy.current_row}-${copy.current_slot}` : 
            'Not set';
        
        const html = `
            <div class="copy-details">
                <div class="copy-details-header">
                    <h4>Copy: ${escapeHtml(copy.copy_number)}</h4>
                    <span class="category-badge">${escapeHtml(book.title)}</span>
                </div>
                
                <div class="copy-details-grid">
                    <div class="copy-details-item">
                        <label><i class="fa fa-barcode"></i> Barcode</label>
                        <p>${copy.barcode ? escapeHtml(copy.barcode) : 'Not set'}</p>
                    </div>
                    
                    <div class="copy-details-item">
                        <label><i class="fa fa-circle"></i> Status</label>
                        <p><span class="copy-status status-${copy.status}">${copy.status}</span></p>
                    </div>
                    
                    <div class="copy-details-item">
                        <label><i class="fa fa-clipboard-check"></i> Condition</label>
                        <p><span class="copy-condition condition-${copy.book_condition}">${copy.book_condition}</span></p>
                    </div>
                    
                    <div class="copy-details-item">
                        <label><i class="fa fa-map-marker"></i> Location</label>
                        <p>${location}</p>
                    </div>
                </div>
                
                ${copy.acquisition_date ? `
                    <div class="copy-details-grid">
                        <div class="copy-details-item">
                            <label><i class="fa fa-calendar"></i> Acquisition Date</label>
                            <p>${copy.acquisition_date}</p>
                        </div>
                        
                        ${copy.purchase_price ? `
                            <div class="copy-details-item">
                                <label><i class="fa fa-money"></i> Purchase Price</label>
                                <p>₱${parseFloat(copy.purchase_price).toFixed(2)}</p>
                            </div>
                        ` : ''}
                    </div>
                ` : ''}
                
                ${copy.notes ? `
                    <div class="copy-details-section">
                        <h5><i class="fa fa-sticky-note"></i> Notes</h5>
                        <p>${escapeHtml(copy.notes)}</p>
                    </div>
                ` : ''}
                
                <div class="copy-details-footer">
                    <small class="text-muted">
                        <i class="fa fa-clock"></i>
                        Created: ${new Date(copy.created_at).toLocaleDateString()}
                        ${copy.updated_at ? ` | Updated: ${new Date(copy.updated_at).toLocaleDateString()}` : ''}
                    </small>
                </div>
            </div>
        `;
        
        document.getElementById('copyDetailsModalTitle').innerHTML = `<i class="fa fa-copy"></i> Copy: ${escapeHtml(copy.copy_number)}`;
        document.getElementById('copyDetailsContent').innerHTML = html;
        showCopyDetailsModal();
        
    } catch (error) {
        alert('Error loading copy details: ' + error.message);
    }
}

// Edit copy
async function editCopy(copyId) {
    try {
        const response = await fetch(`../api/book_copies_single.php?copy_id=${copyId}`);
        if (!response.ok) throw new Error('Failed to fetch copy details');
        
        const copy = await response.json();
        
        // Populate form
        document.getElementById('editCopyId').value = copy.id;
        document.getElementById('editCopyNumber').value = copy.copy_number;
        document.getElementById('editBarcode').value = copy.barcode || '';
        document.getElementById('editStatus').value = copy.status;
        document.getElementById('editCondition').value = copy.book_condition;
        document.getElementById('editSection').value = copy.current_section || '';
        document.getElementById('editShelf').value = copy.current_shelf || '';
        document.getElementById('editRow').value = copy.current_row || '';
        document.getElementById('editSlot').value = copy.current_slot || '';
        document.getElementById('editNotes').value = copy.notes || '';
        
        document.getElementById('editCopyModalTitle').innerHTML = `<i class="fa fa-edit"></i> Edit Copy: ${escapeHtml(copy.copy_number)}`;
        showEditCopyModal();
        
        // Check slot availability if location is set
        if (copy.current_section && copy.current_shelf && copy.current_row && copy.current_slot) {
            setTimeout(checkSlotAvailability, 100);
        }
        
    } catch (error) {
        alert('Error loading copy for editing: ' + error.message);
    }
}

// View Book Details with cover image and price
async function viewBook(id) {
    try {
        const response = await fetch(`../api/dispatch.php?resource=books&id=${id}`);
        if (!response.ok) throw new Error('Failed to fetch book details');
        
        const book = await response.json();
        
        // Check for cover image
        const cover_image = book.cover_image_cache || book.cover_image || null;
        const cover_url = cover_image ? '../uploads/covers/' + escapeHtml(cover_image) : '../assets/images/default-book-cover.jpg';
        
        // Format price
        const price = book.price || 0;
        const formatted_price = price > 0 ? '₱' + parseFloat(price).toFixed(2) : '₱0.00';
        
        // Create HTML content
        const html = `
            <div class="book-details">
                <div class="book-details-header">
                    <div class="book-details-cover">
                        <img src="${cover_url}" 
                             alt="${escapeHtml(book.title)}" 
                             onerror="this.src='../assets/images/default-book-cover.jpg'">
                    </div>
                    <div class="book-details-info">
                        <h4>${escapeHtml(book.title)}</h4>
                        <div class="book-details-meta">
                            <div class="book-details-meta-item">
                                <i class="fa fa-user"></i>
                                <span>${escapeHtml(book.author)}</span>
                            </div>
                            <div class="book-details-meta-item">
                                <i class="fa fa-money"></i>
                                <span class="price-badge">${formatted_price}</span>
                            </div>
                            ${book.year_published ? `
                                <div class="book-details-meta-item">
                                    <i class="fa fa-calendar"></i>
                                    <span>${book.year_published}</span>
                                </div>
                            ` : ''}
                            ${book.isbn ? `
                                <div class="book-details-meta-item">
                                    <i class="fa fa-barcode"></i>
                                    <span>${escapeHtml(book.isbn)}</span>
                                </div>
                            ` : ''}
                        </div>
                        ${book.publisher ? `
                            <div class="book-details-meta-item">
                                <i class="fa fa-building"></i>
                                <span>${escapeHtml(book.publisher)}</span>
                            </div>
                        ` : ''}
                        ${book.category ? `
                            <div class="book-details-meta-item">
                                <i class="fa fa-tag"></i>
                                <span class="category-badge">${escapeHtml(book.category)}</span>
                            </div>
                        ` : ''}
                    </div>
                </div>
                
                <div class="book-details-grid">
                    <div class="book-details-item">
                        <label><i class="fa fa-copy"></i> Total Copies</label>
                        <p>${book.total_copies_cache || 0}</p>
                    </div>
                    
                    <div class="book-details-item">
                        <label><i class="fa fa-check-circle"></i> Available Copies</label>
                        <p>${book.available_copies_cache || 0}</p>
                    </div>
                    
                    ${book.category_id ? `
                        <div class="book-details-item">
                            <label><i class="fa fa-sitemap"></i> Category ID</label>
                            <p>${book.category_id}</p>
                        </div>
                    ` : ''}
                </div>
                
                ${book.description ? `
                    <div class="book-details-section">
                        <h5><i class="fa fa-align-left"></i> Description</h5>
                        <p>${escapeHtml(book.description)}</p>
                    </div>
                ` : ''}
                
                <div class="book-details-footer">
                    <small class="text-muted">
                        <i class="fa fa-clock"></i>
                        Created: ${new Date(book.created_at).toLocaleDateString()}
                        ${book.updated_at ? ` | Updated: ${new Date(book.updated_at).toLocaleDateString()}` : ''}
                    </small>
                </div>
            </div>
        `;
        
        document.getElementById('viewModalTitle').innerHTML = `<i class="fa fa-book"></i> ${escapeHtml(book.title)}`;
        document.getElementById('bookDetailsContent').innerHTML = html;
        document.getElementById('viewModal').style.display = 'flex';
        
    } catch (error) {
        alert('Error loading book details: ' + error.message);
    }
}


// Submit Book Request
async function submitBookRequest() {
    const form = document.getElementById('requestBookForm');
    if (!form.checkValidity()) {
        alert('Please fill in all required fields');
        return;
    }
    
    // Prepare request data - MATCHING WHAT book_request.php EXPECTS
    const requestData = {
        title: document.getElementById('requestTitle').value.trim(),
        author: document.getElementById('requestAuthor').value.trim(),
        copies: document.getElementById('requestCopies').value || 1,
        reason: document.getElementById('requestReason').value.trim(),
        url: '' // Optional URL field that book_request.php expects
    };
    
    // Add optional fields if they have values
    const isbn = document.getElementById('requestISBN').value.trim();
    if (isbn) {
        requestData.isbn = isbn;
    }
    
    const publisher = document.getElementById('requestPublisher').value.trim();
    if (publisher) {
        requestData.publisher = publisher;
    }
    
    const year = document.getElementById('requestYear').value.trim();
    if (year) {
        requestData.year_published = year;
    }
    
    const price = document.getElementById('requestPrice').value.trim();
    if (price && parseFloat(price) > 0) {
        requestData.price = price;
    }
    
    const description = document.getElementById('requestDescription').value.trim();
    if (description) {
        requestData.description = description;
    }
    
    // Handle category (either category_id or custom category)
    const categoryId = document.getElementById('requestCategory').value;
    const customCategory = document.getElementById('requestCategoryCustom').value.trim();
    
    if (categoryId) {
        requestData.category_id = categoryId;
        // Also get the category name from the select option
        const selectElement = document.getElementById('requestCategory');
        const selectedOption = selectElement.options[selectElement.selectedIndex];
        if (selectedOption) {
            requestData.category = selectedOption.text;
        }
    } else if (customCategory) {
        requestData.category = customCategory;
    }
    
    // Show loading state
    const submitBtn = document.getElementById('submitRequest');
    const originalText = submitBtn.innerHTML;
    submitBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Submitting...';
    submitBtn.disabled = true;
    
    try {
        // Log the data being sent
        console.log('Sending request data:', requestData);
        
        const response = await fetch('../api/book_request.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(requestData)
        });
        
        // Check if response is JSON
        const contentType = response.headers.get('content-type');
        if (!contentType || !contentType.includes('application/json')) {
            const text = await response.text();
            console.error('Non-JSON response:', text.substring(0, 200));
            throw new Error('Server returned non-JSON response. Check server logs.');
        }
        
        const result = await response.json();
        
        if (!response.ok) {
            throw new Error(result.error || 'Request failed');
        }
        
        alert(`Book request submitted successfully!\nTitle: ${requestData.title}\nCopies Requested: ${requestData.copies || 1}\n\nThe Financial Department will review and notify you of the decision.`);
        closeRequestBookModal();
        
        // Show success message and refresh page after 2 seconds
        setTimeout(() => {
            window.location.reload();
        }, 2000);
        
    } catch (error) {
        alert('Error submitting request: ' + error.message);
        console.error('Error details:', error);
        // Reset button state
        submitBtn.innerHTML = originalText;
        submitBtn.disabled = false;
    }
}

// Utility function to escape HTML
function escapeHtml(text) {
    if (text === null || text === undefined) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

// Event Listeners
document.addEventListener('DOMContentLoaded', function() {
    // Generate Books Button
    document.getElementById('btnGenerateBooks').addEventListener('click', generateBooksExcel);
    
    // Request Book Button from Tab
    document.getElementById('btnRequestBookTab').addEventListener('click', showRequestBookModal);
    
    // Request Book Button
    document.getElementById('btnRequestBook').addEventListener('click', showRequestBookModal);
    
    // Submit Request Button
    document.getElementById('submitRequest').addEventListener('click', submitBookRequest);
    
    // Load AI recommendations if on AI tab
    if (document.getElementById('ai-tab').classList.contains('active')) {
        loadAIRecommendations();
    }
    
    // Add Copies buttons on table rows
    document.querySelectorAll('.add-copies-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            const bookId = this.getAttribute('data-id');
            const bookTitle = this.getAttribute('data-title');
            showCopiesModal(bookId, bookTitle);
        });
    });
    
    // Archive Book Buttons
    document.querySelectorAll('.archive-book-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            const bookId = this.getAttribute('data-id');
            const bookTitle = this.getAttribute('data-title');
            showArchiveReasonModal(bookId, bookTitle);
        });
    });
    
    // Restore Book Buttons
    document.querySelectorAll('.restore-book-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            const archiveId = this.getAttribute('data-id');
            const bookTitle = this.getAttribute('data-title');
            showRestoreModal(archiveId, bookTitle);
        });
    });
    
    // Confirm Archive Button
    document.getElementById('confirmArchiveBtn').addEventListener('click', archiveBook);
    
    // Confirm Restore Button
    document.getElementById('confirmRestoreBtn').addEventListener('click', restoreBook);
    
    // Edit Book Buttons
    document.querySelectorAll('.edit-book-btn').forEach(btn => {
        btn.addEventListener('click', async function() {
            const id = this.getAttribute('data-id');
            try {
                const response = await fetch(`../api/dispatch.php?resource=books&id=${id}`);
                if (!response.ok) throw new Error('Failed to fetch book data');
                
                const book = await response.json();
                
                // Populate form
                document.getElementById('bookId').value = book.id;
                document.getElementById('bookTitle').value = book.title || '';
                document.getElementById('bookAuthor').value = book.author || '';
                document.getElementById('bookISBN').value = book.isbn || '';
                document.getElementById('bookPrice').value = book.price || '0.00';
                document.getElementById('bookCategory').value = book.category_id || '';
                document.getElementById('bookCategoryCustom').value = book.category || '';
                document.getElementById('bookPublisher').value = book.publisher || '';
                document.getElementById('bookYear').value = book.year_published || '';
                document.getElementById('bookDescription').value = book.description || '';
                document.getElementById('existingCoverImage').value = book.cover_image || '';
                
                // Set cover preview
                const cover_image = book.cover_image_cache || book.cover_image;
                if (cover_image) {
                    document.getElementById('coverPreview').src = '../uploads/covers/' + escapeHtml(cover_image);
                } else {
                    document.getElementById('coverPreview').src = '../assets/images/default-book-cover.jpg';
                }
                
                // Set modal title
                document.getElementById('bookModalTitle').innerHTML = 
                    `<i class="fa fa-edit"></i><span>Edit: ${escapeHtml(book.title)}</span>`;
                
                document.getElementById('bookModal').style.display = 'flex';
                
            } catch (error) {
                alert('Error loading book for editing: ' + error.message);
            }
        });
    });
    
    // Save Book (Edit)
    document.getElementById('saveBook').addEventListener('click', async function() {
        const form = document.getElementById('bookForm');
        if (!form.checkValidity()) {
            alert('Please fill in all required fields');
            return;
        }
        
        // Prepare book data
        const bookData = new FormData();
        bookData.append('title', document.getElementById('bookTitle').value.trim());
        bookData.append('author', document.getElementById('bookAuthor').value.trim());
        bookData.append('isbn', document.getElementById('bookISBN').value.trim() || '');
        bookData.append('price', document.getElementById('bookPrice').value || '0.00');
        bookData.append('publisher', document.getElementById('bookPublisher').value.trim() || '');
        bookData.append('year_published', document.getElementById('bookYear').value || '');
        bookData.append('description', document.getElementById('bookDescription').value.trim() || '');
        
        // Handle category (either category_id or custom category)
        const categoryId = document.getElementById('bookCategory').value;
        const customCategory = document.getElementById('bookCategoryCustom').value.trim();
        
        if (categoryId) {
            bookData.append('category_id', categoryId);
        } else if (customCategory) {
            bookData.append('category', customCategory);
        }
        
        const id = document.getElementById('bookId').value;
        
        // Handle cover image upload
        const coverFile = document.getElementById('coverImage').files[0];
        if (coverFile) {
            bookData.append('cover_image', coverFile);
        }
        
        try {
            const csrf = sessionStorage.getItem('csrf') || '';
            const url = `../api/books.php?action=update&id=${id}`;
            
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'X-CSRF-Token': csrf
                },
                body: bookData
            });
            
            const result = await response.json();
            
            if (!response.ok) {
                throw new Error(result.error || 'Save failed');
            }
            
            alert('Book updated successfully!');
            closeModal();
            window.location.reload();
            
        } catch (error) {
            alert('Error saving book: ' + error.message);
        }
    });
    
    // Save Copies
    document.getElementById('saveCopies').addEventListener('click', async function() {
        const form = document.getElementById('copiesForm');
        if (!form.checkValidity()) {
            alert('Please fill in all required fields');
            return;
        }
        
        const bookId = document.getElementById('copyBookId').value;
        const copiesCount = parseInt(document.getElementById('copiesCount').value);
        const condition = document.getElementById('copiesCondition').value;
        const notes = document.getElementById('copiesNotes').value.trim();
        
        if (copiesCount < 1) {
            alert('Please enter at least 1 copy');
            return;
        }
        
        try {
            const csrf = sessionStorage.getItem('csrf') || '';
            const response = await fetch('../api/book_copies.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrf
                },
                body: JSON.stringify({
                    book_id: bookId,
                    count: copiesCount,
                    condition: condition,
                    notes: notes
                })
            });
            
            const result = await response.json();
            
            if (!response.ok) {
                throw new Error(result.error || 'Failed to add copies');
            }
            
            alert(`Successfully added ${copiesCount} copy/copies!`);
            closeCopiesModal();
            
            // Refresh the page to update counts
            window.location.reload();
            
        } catch (error) {
            alert('Error adding copies: ' + error.message);
        }
    });
    
    // Save Edit Copy
    document.getElementById('saveEditCopy').addEventListener('click', async function() {
        const copyId = document.getElementById('editCopyId').value;
        const section = document.getElementById('editSection').value;
        const shelf = document.getElementById('editShelf').value;
        const row = document.getElementById('editRow').value;
        const slot = document.getElementById('editSlot').value;
        
        // Check if trying to place in occupied slot
        if (section && shelf && row && slot) {
            try {
                const checkResponse = await fetch(`../api/ai_recommendations.php?action=check_slot&section=${section}&shelf=${shelf}&row=${row}&slot=${slot}`);
                if (checkResponse.ok) {
                    const checkResult = await checkResponse.json();
                    if (checkResult.occupied && !confirm(`This slot is occupied by "${checkResult.book_title}". Are you sure you want to place another book here?`)) {
                        return;
                    }
                }
            } catch (error) {
                console.warn('Could not check slot occupancy:', error);
            }
        }
        
        const copyData = {
            copy_number: document.getElementById('editCopyNumber').value.trim(),
            barcode: document.getElementById('editBarcode').value.trim() || null,
            status: document.getElementById('editStatus').value,
            book_condition: document.getElementById('editCondition').value,
            current_section: section || null,
            current_shelf: shelf || null,
            current_row: row || null,
            current_slot: slot || null,
            notes: document.getElementById('editNotes').value.trim() || null
        };
        
        try {
            const csrf = sessionStorage.getItem('csrf') || '';
            const response = await fetch(`../api/book_copies_single.php?copy_id=${copyId}`, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrf
                },
                body: JSON.stringify(copyData)
            });
            
            if (!response.ok) {
                const error = await response.json();
                throw new Error(error.error || 'Update failed');
            }
            
            alert('Copy updated successfully!');
            closeEditCopyModal();
            
            // If the copies modal is open, refresh it
            if (document.getElementById('viewCopiesModal').style.display === 'flex') {
                // Find which book we're viewing copies for
                const bookIdMatch = document.getElementById('viewCopiesModalTitle').textContent.match(/id: (\d+)/i);
                if (bookIdMatch) {
                    showCopies(bookIdMatch[1]);
                }
            } else {
                // Otherwise reload the page
                window.location.reload();
            }
            
        } catch (error) {
            alert('Error updating copy: ' + error.message);
        }
    });
    
    // Category selection logic for both forms
    const categorySelectors = ['bookCategory', 'requestCategory'];
    const customCategorySelectors = ['bookCategoryCustom', 'requestCategoryCustom'];
    
    categorySelectors.forEach((selector, index) => {
        const categorySelect = document.getElementById(selector);
        const customCategoryInput = document.getElementById(customCategorySelectors[index]);
        
        if (categorySelect) {
            categorySelect.addEventListener('change', function() {
                if (this.value && customCategoryInput) {
                    customCategoryInput.value = '';
                }
            });
        }
        
        if (customCategoryInput) {
            customCategoryInput.addEventListener('input', function() {
                if (this.value.trim() && categorySelect) {
                    categorySelect.value = '';
                }
            });
        }
    });
    
    // Click on cover image to trigger file input
    const coverPreview = document.getElementById('coverPreview');
    if (coverPreview) {
        coverPreview.addEventListener('click', function() {
            document.getElementById('coverImage').click();
        });
    }
    
    // Close modals on outside click
    window.addEventListener('click', function(event) {
        const modals = [
            'bookModal', 'viewModal', 'copiesModal', 'viewCopiesModal', 
            'copyDetailsModal', 'editCopyModal', 'slotOccupancyModal', 
            'requestBookModal', 'viewRequestModal', 'viewArchiveModal',
            'archiveReasonModal', 'restoreModal'
        ];
        
        modals.forEach(modalId => {
            const modal = document.getElementById(modalId);
            if (event.target === modal) {
                if (modalId === 'bookModal') closeModal();
                if (modalId === 'viewModal') closeViewModal();
                if (modalId === 'copiesModal') closeCopiesModal();
                if (modalId === 'viewCopiesModal') closeViewCopiesModal();
                if (modalId === 'copyDetailsModal') closeCopyDetailsModal();
                if (modalId === 'editCopyModal') closeEditCopyModal();
                if (modalId === 'slotOccupancyModal') closeSlotOccupancyModal();
                if (modalId === 'requestBookModal') closeRequestBookModal();
                if (modalId === 'viewRequestModal') closeViewRequestModal();
                if (modalId === 'viewArchiveModal') closeViewArchiveModal();
                if (modalId === 'archiveReasonModal') closeArchiveReasonModal();
                if (modalId === 'restoreModal') closeRestoreModal();
            }
        });
    });
    
    // Close modals with Escape key
    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') {
            closeModal();
            closeViewModal();
            closeCopiesModal();
            closeViewCopiesModal();
            closeCopyDetailsModal();
            closeEditCopyModal();
            closeSlotOccupancyModal();
            closeRequestBookModal();
            closeViewRequestModal();
            closeViewArchiveModal();
            closeArchiveReasonModal();
            closeRestoreModal();
        }
    });
});
</script>

<?php include __DIR__ . '/_footer.php'; ?>