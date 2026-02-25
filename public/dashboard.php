<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();
$pdo = DB::conn();
$user = current_user();
$isStudent = in_array($user['role'] ?? '', ['student','non_staff'], true);
$isStaff = in_array($user['role'] ?? '', ['admin','librarian','assistant'], true);

function quickCount(PDO $pdo, string $table): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
}

$totalBooks = (int)$pdo->query('SELECT COALESCE(SUM(total_copies_cache),0) FROM books')->fetchColumn();
$availableBooks = (int)$pdo->query('SELECT COALESCE(SUM(available_copies_cache),0) FROM books')->fetchColumn();
$totalMembers = quickCount($pdo, 'patrons');

function countByStatus(PDO $pdo, string $table, string $status, ?int $patronId = null): int {
    if ($patronId === null) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE status = :status");
        $stmt->execute([':status' => $status]);
        return (int)$stmt->fetchColumn();
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE status = :status AND patron_id = :pid");
    $stmt->execute([':status' => $status, ':pid' => $patronId]);
    return (int)$stmt->fetchColumn();
}

$issuedBooksCount = countByStatus($pdo, 'borrow_logs', 'borrowed');
$totalFines = (float)$pdo->query('SELECT COALESCE(SUM(late_fee),0) FROM borrow_logs')->fetchColumn();
$totalOverdueCount = countByStatus($pdo, 'borrow_logs', 'overdue');
$pendingRequests = (int)$pdo->query("SELECT COUNT(*) FROM reservations WHERE status = 'pending'")->fetchColumn();

$patronId = $isStudent ? (int)($user['patron_id'] ?? 0) : null;
$borrowed = countByStatus($pdo, 'borrow_logs', 'borrowed', $patronId);
$overdue = countByStatus($pdo, 'borrow_logs', 'overdue', $patronId);

if ($patronId === null) {
    $stmtActive = $pdo->query(
        "SELECT COUNT(*) FROM reservations r
         WHERE r.status IN ('approved','active')
           AND NOT EXISTS (SELECT 1 FROM borrow_logs bl
                           WHERE bl.book_id = r.book_id
                             AND bl.patron_id = r.patron_id
                             AND bl.status = 'returned')"
    );
    $activeReservations = (int)$stmtActive->fetchColumn();
} else {
    $stmtActive = $pdo->prepare(
        "SELECT COUNT(*) FROM reservations r
         WHERE r.status IN ('approved','active')
           AND r.patron_id = :pid
           AND NOT EXISTS (SELECT 1 FROM borrow_logs bl
                           WHERE bl.book_id = r.book_id
                             AND bl.patron_id = r.patron_id
                             AND bl.status = 'returned')"
    );
    $stmtActive->execute([':pid' => $patronId]);
    $activeReservations = (int)$stmtActive->fetchColumn();
}

if ($patronId === null) {
    $stmtPend = $pdo->query("SELECT COUNT(*) FROM reservations WHERE status = 'pending'");
    $pendingReports = (int)$stmtPend->fetchColumn();
} else {
    $stmtPend = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE status = 'pending' AND patron_id = :pid");
    $stmtPend->execute([':pid' => $patronId]);
    $pendingReports = (int)$stmtPend->fetchColumn();
}

if ($patronId === null) {
    $activeReservationsList = $pdo->query(
        "SELECT r.id, p.name AS patron, b.title AS book, b.category AS category, r.reserved_at " .
        "FROM reservations r " .
        "JOIN patrons p ON r.patron_id = p.id " .
        "JOIN books b ON r.book_id = b.id " .
        "WHERE r.status IN ('approved','active') " .
        "  AND NOT EXISTS (SELECT 1 FROM borrow_logs bl " .
        "                  WHERE bl.book_id = r.book_id " .
        "                    AND bl.patron_id = r.patron_id " .
        "                    AND bl.status = 'returned') " .
        "ORDER BY r.reserved_at DESC LIMIT 8"
    )->fetchAll();
} else {
    $stmtAR = $pdo->prepare(
        "SELECT r.id, b.title AS book, b.category AS category, r.reserved_at " .
        "FROM reservations r " .
        "JOIN books b ON r.book_id = b.id " .
        "WHERE r.status IN ('approved','active') AND r.patron_id = :pid " .
        "  AND NOT EXISTS (SELECT 1 FROM borrow_logs bl " .
        "                  WHERE bl.book_id = r.book_id " .
        "                    AND bl.patron_id = r.patron_id " .
        "                    AND bl.status = 'returned') " .
        "ORDER BY r.reserved_at DESC LIMIT 8"
    );
    $stmtAR->execute([':pid' => $patronId]);
    $activeReservationsList = $stmtAR->fetchAll();
}

if ($patronId === null) {
    $pendingReportsList = $pdo->query(
        "SELECT r.id, p.name AS patron, b.title AS book, b.category AS category, r.reserved_at " .
        "FROM reservations r " .
        "JOIN patrons p ON r.patron_id = p.id " .
        "JOIN books b ON r.book_id = b.id " .
        "WHERE r.status = 'pending' " .
        "ORDER BY r.reserved_at DESC LIMIT 8"
    )->fetchAll();
} else {
    $stmtPR = $pdo->prepare(
        "SELECT r.id, b.title AS book, b.category AS category, r.reserved_at " .
        "FROM reservations r " .
        "JOIN books b ON r.book_id = b.id " .
        "WHERE r.status = 'pending' AND r.patron_id = :pid " .
        "ORDER BY r.reserved_at DESC LIMIT 8"
    );
    $stmtPR->execute([':pid' => $patronId]);
    $pendingReportsList = $stmtPR->fetchAll();
}

// ==================== REPORTS & ANALYTICS DATA ====================

// 1. KEY PERFORMANCE INDICATORS (KPIs)
$kpis = [];

$stmt = $pdo->query('SELECT COUNT(*) as count FROM books WHERE is_active = 1');
$kpis['total_books'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as count FROM book_copies WHERE status = "available" AND is_active = 1');
$kpis['available_copies'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as count FROM patrons WHERE status = "active"');
$kpis['active_patrons'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as count FROM borrow_logs WHERE status IN ("borrowed", "overdue")');
$kpis['active_borrows'] = (int)$stmt->fetchColumn();

$currentMonth = date('Y-m');
$stmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0) as total FROM receipts WHERE DATE_FORMAT(payment_date, "%Y-%m") = :month AND status = "paid"');
$stmt->execute([':month' => $currentMonth]);
$kpis['monthly_fines'] = (float)$stmt->fetchColumn();

// 2. AI ANALYTICS
$aiStats = [];

$stmt = $pdo->query('SELECT COUNT(*) as total FROM ai_placement_history');
$aiStats['total_placements'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as correct FROM ai_placement_history WHERE is_correct = 1');
$aiStats['correct_placements'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as incorrect FROM ai_placement_history WHERE is_correct = 0');
$aiStats['incorrect_placements'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT AVG(confidence_score) as avg_confidence FROM ai_placement_history');
$avgConfidence = $stmt->fetchColumn();
$aiStats['avg_confidence'] = $avgConfidence ? round((float)$avgConfidence * 100, 1) : 0;

// Accuracy percentage
$aiStats['accuracy'] = $aiStats['total_placements'] > 0 
    ? round(($aiStats['correct_placements'] / $aiStats['total_placements']) * 100, 1) 
    : 0;

// Monthly AI accuracy trend
$currentYear = (int)date('Y');
$stmtAi = $pdo->prepare(
    'SELECT MONTH(placement_date) AS month,
            COUNT(*) as total,
            SUM(CASE WHEN is_correct = 1 THEN 1 ELSE 0 END) as correct
     FROM ai_placement_history
     WHERE YEAR(placement_date) = :yr
     GROUP BY month
     ORDER BY month'
);
$stmtAi->execute([':yr' => $currentYear]);
$aiRows = $stmtAi->fetchAll();
$aiMonthLabels = [];
$aiAccuracyData = [];
$aiPlacementData = [];

for ($m = 1; $m <= 12; $m++) {
    $aiMonthLabels[] = date('M', mktime(0, 0, 0, $m, 1));
    $found = false;
    foreach ($aiRows as $row) {
        if ((int)$row['month'] == $m) {
            $accuracy = $row['total'] > 0 ? round(($row['correct'] / $row['total']) * 100, 1) : 0;
            $aiAccuracyData[] = $accuracy;
            $aiPlacementData[] = (int)$row['total'];
            $found = true;
            break;
        }
    }
    if (!$found) {
        $aiAccuracyData[] = 0;
        $aiPlacementData[] = 0;
    }
}

// AI misplacement hotspots
$stmtHotspots = $pdo->query(
    'SELECT bc.current_section, COUNT(*) as misplaced_count
     FROM misplacement_logs ml
     JOIN book_copies bc ON ml.book_copy_id = bc.id
     WHERE ml.status = "detected"
     GROUP BY bc.current_section
     ORDER BY misplaced_count DESC
     LIMIT 3'
);
$misplacementHotspots = $stmtHotspots->fetchAll();

// Category-wise AI accuracy
$stmtCatAccuracy = $pdo->query(
    'SELECT 
        c.name as category_name,
        COUNT(aph.id) as total_placements,
        SUM(CASE WHEN aph.is_correct = 1 THEN 1 ELSE 0 END) as correct_placements
     FROM ai_placement_history aph
     JOIN books b ON aph.book_id = b.id
     JOIN categories c ON b.category_id = c.id
     GROUP BY c.id, c.name
     HAVING COUNT(aph.id) > 0
     ORDER BY (SUM(CASE WHEN aph.is_correct = 1 THEN 1 ELSE 0 END) / COUNT(aph.id)) DESC
     LIMIT 5'
);
$categoryAccuracy = $stmtCatAccuracy->fetchAll();

// 3. MOST BORROWED BOOKS
$stmtMostBorrowed = $pdo->query(
    'SELECT b.id, b.title, b.author, b.category, COUNT(bl.id) as borrow_count,
            (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id AND bc.is_active = 1) as total_copies,
            (SELECT COUNT(*) FROM book_copies bc WHERE bc.book_id = b.id AND bc.status = "available") as available_copies
     FROM books b
     LEFT JOIN borrow_logs bl ON b.id = bl.book_id
     WHERE b.is_active = 1
     GROUP BY b.id, b.title, b.author, b.category
     ORDER BY borrow_count DESC
     LIMIT 20'
);
$mostBorrowedBooks = $stmtMostBorrowed->fetchAll();

// 4. MOST DOWNLOADED EBOOKS
$stmtMostDownloaded = $pdo->query(
    'SELECT e.id, e.title, e.author, e.download_count, e.view_count,
            ec.name as category_name, e.access_type
     FROM ebooks e
     LEFT JOIN ebook_categories ec ON e.category_id = ec.id
     WHERE e.is_active = 1
     ORDER BY e.download_count DESC
     LIMIT 20'
);
$mostDownloadedEbooks = $stmtMostDownloaded->fetchAll();

// 5. MONTHLY STATISTICS
$stmtBor = $pdo->prepare(
    'SELECT MONTH(borrowed_at) AS month, COUNT(*) AS count
     FROM borrow_logs
     WHERE YEAR(borrowed_at) = :yr
     GROUP BY month'
);
$stmtBor->execute([':yr' => $currentYear]);
$borRows = $stmtBor->fetchAll();
$borMap = [];
foreach ($borRows as $r) {
    $borMap[(int)$r['month']] = (int)$r['count'];
}

$stmtRet = $pdo->prepare(
    'SELECT MONTH(returned_at) AS month, COUNT(*) AS count
     FROM borrow_logs
     WHERE returned_at IS NOT NULL AND YEAR(returned_at) = :yr
     GROUP BY month'
);
$stmtRet->execute([':yr' => $currentYear]);
$retRows = $stmtRet->fetchAll();
$retMap = [];
foreach ($retRows as $r) {
    $retMap[(int)$r['month']] = (int)$r['count'];
}

$stmtRes = $pdo->prepare(
    'SELECT MONTH(reserved_at) AS month, COUNT(*) AS count
     FROM reservations
     WHERE YEAR(reserved_at) = :yr AND status IN ("approved", "fulfilled")
     GROUP BY month'
);
$stmtRes->execute([':yr' => $currentYear]);
$resRows = $stmtRes->fetchAll();
$resMap = [];
foreach ($resRows as $r) {
    $resMap[(int)$r['month']] = (int)$r['count'];
}

$monthLabels = [];
$borrowCounts = [];
$returnCounts = [];
$reservationCounts = [];
for ($m = 1; $m <= 12; $m++) {
    $monthLabels[] = date('M', mktime(0, 0, 0, $m, 1));
    $borrowCounts[] = $borMap[$m] ?? 0;
    $returnCounts[] = $retMap[$m] ?? 0;
    $reservationCounts[] = $resMap[$m] ?? 0;
}

// 6. BOOK CATEGORIES DISTRIBUTION
$stmtCat = $pdo->query('SELECT category, COUNT(*) AS count FROM books WHERE is_active = 1 GROUP BY category ORDER BY count DESC');
$catLabels = [];
$catCounts = [];
$catColors = ['#3B82F6', '#10B981', '#F59E0B', '#EF4444', '#8B5CF6', '#EC4899', '#06B6D4', '#F97316'];
$categoryResults = $stmtCat->fetchAll();
foreach ($categoryResults as $row) {
    $catLabels[] = $row['category'] ?: 'Uncategorised';
    $catCounts[] = (int)$row['count'];
}

// 7. OVERDUE BOOKS
$stmtOv = $pdo->query(
    'SELECT bl.id, bl.book_id, bl.patron_id, bl.due_date, bl.late_fee, bl.borrowed_at,
            b.title AS book_title, p.name AS patron_name, p.library_id
     FROM borrow_logs bl
     JOIN books b ON bl.book_id = b.id
     JOIN patrons p ON bl.patron_id = p.id
     WHERE bl.status = "overdue"
     ORDER BY bl.due_date ASC'
);
$overdueRows = [];
$now = new DateTime();
foreach ($stmtOv->fetchAll() as $row) {
    $due = new DateTime($row['due_date']);
    $borrowed = new DateTime($row['borrowed_at']);
    $interval = $due->diff($now);
    $daysOver = (int)$interval->format('%r%a');
    if ($daysOver < 0) $daysOver = 0;
    
    $totalDays = $borrowed->diff($due)->days;
    $overduePercentage = $totalDays > 0 ? min(100, ($daysOver / $totalDays) * 100) : 100;
    
    $overdueRows[] = [
        'title' => $row['book_title'],
        'borrower' => $row['patron_name'],
        'library_id' => $row['library_id'],
        'due_date' => date('M d, Y', strtotime($row['due_date'])),
        'days_overdue' => $daysOver,
        'overdue_percentage' => $overduePercentage,
        'fine' => number_format((float)$row['late_fee'], 2)
    ];
}

// 8. TOP PATRONS
$stmtPat = $pdo->query(
    'SELECT p.name, p.library_id, COUNT(*) AS total_borrows,
            SUM(CASE WHEN bl.status = "overdue" THEN 1 ELSE 0 END) as overdue_count
     FROM borrow_logs bl
     JOIN patrons p ON bl.patron_id = p.id
     WHERE p.status = "active"
     GROUP BY p.id, p.name, p.library_id
     ORDER BY total_borrows DESC
     LIMIT 8'
);
$topPatrons = $stmtPat->fetchAll();

// 9. BOOK CONDITION STATISTICS
$stmtCond = $pdo->query(
    'SELECT book_condition, COUNT(*) as count 
     FROM book_copies 
     WHERE is_active = 1 
     GROUP BY book_condition 
     ORDER BY count DESC'
);
$conditionData = $stmtCond->fetchAll();

include __DIR__ . '/_header.php';
?>

<style>
:root {
    --primary-blue: #3b82f6;
    --success-green: #10b981;
    --warning-orange: #f59e0b;
    --danger-red: #ef4444;
    --info-teal: #06b6d4;
    --purple: #8b5cf6;
    --pink: #ec4899;
    --ai-purple: #8b5cf6;
    --ai-indigo: #6366f1;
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
}

.dashboard-header {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    padding: 2rem;
    border-radius: 12px;
    margin-bottom: 2rem;
    box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
}

.welcome-section h1 {
    margin: 0;
    font-size: 2rem;
    font-weight: 600;
}

.welcome-name {
    color: #ffd700;
    text-shadow: 0 2px 4px rgba(0,0,0,0.2);
}

.welcome-subtitle {
    margin: 0.5rem 0 0;
    opacity: 0.9;
    font-size: 1rem;
}

.stats-banner {
    display: flex;
    gap: 3rem;
    margin-top: 1.5rem;
    padding-top: 1.5rem;
    border-top: 1px solid rgba(255,255,255,0.2);
}

.stat-item {
    display: flex;
    flex-direction: column;
    align-items: center;
}

.stat-number {
    font-size: 2rem;
    font-weight: 700;
}

.stat-label {
    font-size: 0.9rem;
    opacity: 0.8;
}

.metric-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 1.5rem;
    margin-bottom: 2rem;
}

.metric-link {
    text-decoration: none;
    color: inherit;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}

.metric-link:hover {
    transform: translateY(-4px);
}

.metric-card {
    background: white;
    border-radius: 12px;
    padding: 1.5rem;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
    display: flex;
    align-items: center;
    gap: 1rem;
    transition: all 0.2s ease;
    border: 1px solid #f0f0f0;
}

.metric-card:hover {
    box-shadow: 0 8px 15px rgba(0,0,0,0.15);
    border-color: #e0e7ff;
}

.metric-icon-container {
    width: 60px;
    height: 60px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.8rem;
}

.metric-content {
    flex: 1;
}

.metric-value {
    font-size: 2rem;
    font-weight: 700;
    margin-bottom: 0.25rem;
    line-height: 1;
}

.metric-title {
    font-size: 0.9rem;
    color: #666;
    font-weight: 500;
}

.metric-blue {
    border-left: 4px solid #3b82f6;
}

.metric-blue .metric-icon-container {
    background: #dbeafe;
    color: #3b82f6;
}

.metric-green {
    border-left: 4px solid #10b981;
}

.metric-green .metric-icon-container {
    background: #d1fae5;
    color: #10b981;
}

.metric-red {
    border-left: 4px solid #ef4444;
}

.metric-red .metric-icon-container {
    background: #fee2e2;
    color: #ef4444;
}

.metric-amber {
    border-left: 4px solid #f59e0b;
}

.metric-amber .metric-icon-container {
    background: #fef3c7;
    color: #f59e0b;
}

.metric-purple {
    border-left: 4px solid #8b5cf6;
}

.metric-purple .metric-icon-container {
    background: #ede9fe;
    color: #8b5cf6;
}

.metric-rose {
    border-left: 4px solid #f43f5e;
}

.metric-rose .metric-icon-container {
    background: #ffe4e6;
    color: #f43f5e;
}

/* Analytics KPIs */
.analytics-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 12px;
    margin-bottom: 20px;
}

.kpi-card {
    background: white;
    border-radius: 8px;
    padding: 15px;
    box-shadow: 0 1px 2px rgba(0,0,0,0.05);
    border-left: 3px solid;
    transition: transform 0.2s ease;
}

.kpi-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
}

.kpi-card.blue { border-color: var(--primary-blue); }
.kpi-card.green { border-color: var(--success-green); }
.kpi-card.orange { border-color: var(--warning-orange); }
.kpi-card.red { border-color: var(--danger-red); }
.kpi-card.purple { border-color: var(--purple); }
.kpi-card.pink { border-color: var(--pink); }
.kpi-card.ai { border-color: var(--ai-purple); }

.kpi-icon {
    font-size: 20px;
    margin-bottom: 10px;
    opacity: 0.9;
}

.kpi-card.blue .kpi-icon { color: var(--primary-blue); }
.kpi-card.green .kpi-icon { color: var(--success-green); }
.kpi-card.orange .kpi-icon { color: var(--warning-orange); }
.kpi-card.red .kpi-icon { color: var(--danger-red); }
.kpi-card.purple .kpi-icon { color: var(--purple); }
.kpi-card.pink .kpi-icon { color: var(--pink); }
.kpi-card.ai .kpi-icon { color: var(--ai-purple); }

.kpi-value {
    font-size: 22px;
    font-weight: 700;
    color: var(--gray-800);
    margin-bottom: 4px;
    line-height: 1;
}

.kpi-label {
    font-size: 12px;
    color: var(--gray-500);
    text-transform: uppercase;
    letter-spacing: 0.05em;
}

/* Analytics Grid */
.analytics-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
    gap: 15px;
    margin: 20px 0;
}

.analytics-panel {
    background: white;
    border-radius: 8px;
    overflow: hidden;
    box-shadow: 0 1px 3px rgba(0,0,0,0.08);
    height: 100%;
    display: flex;
    flex-direction: column;
    max-height: 400px;
    overflow-y: auto;
}

.analytics-panel.ai-panel {
    border: 1px solid rgba(139, 92, 246, 0.2);
}

.panel-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 15px;
    background: linear-gradient(135deg, var(--primary-blue), #2563eb);
    color: white;
    position: sticky;
    top: 0;
    z-index: 10;
}

.panel-header.green { background: linear-gradient(135deg, var(--success-green), #059669); }
.panel-header.orange { background: linear-gradient(135deg, var(--warning-orange), #d97706); }
.panel-header.red { background: linear-gradient(135deg, var(--danger-red), #dc2626); }
.panel-header.purple { background: linear-gradient(135deg, var(--purple), #7c3aed); }
.panel-header.teal { background: linear-gradient(135deg, var(--info-teal), #0891b2); }
.panel-header.ai { background: linear-gradient(135deg, var(--ai-purple), var(--ai-indigo)); }

.panel-title {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 15px;
    font-weight: 600;
}

.panel-title i {
    font-size: 16px;
}

.panel-subtitle {
    font-size: 12px;
    opacity: 0.9;
}

.panel-body {
    padding: 15px;
    flex: 1;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}

/* Chart Containers */
.chart-container {
    position: relative;
    height: 220px;
    width: 100%;
}

/* Progress Bar */
.progress-bar-container {
    width: 100%;
    height: 8px;
    background: var(--gray-200);
    border-radius: 4px;
    margin: 10px 0;
}

.progress-bar {
    height: 100%;
    border-radius: 4px;
    background: linear-gradient(90deg, var(--success-green), var(--primary-blue));
}

.progress-bar.ai-accuracy {
    background: linear-gradient(90deg, var(--ai-purple), var(--ai-indigo));
}

/* Tables */
.analytics-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
}

.analytics-table th {
    text-align: left;
    padding: 10px 12px;
    background: var(--gray-50);
    color: var(--gray-700);
    font-weight: 600;
    border-bottom: 1px solid var(--gray-200);
    text-transform: uppercase;
    font-size: 11px;
    letter-spacing: 0.05em;
    position: sticky;
    top: 0;
    background: var(--gray-50);
    z-index: 5;
}

.analytics-table td {
    padding: 10px 12px;
    border-bottom: 1px solid var(--gray-100);
    color: var(--gray-700);
}

.analytics-table tr:hover {
    background: var(--gray-50);
}

.analytics-table .text-right { text-align: right; }
.analytics-table .text-center { text-align: center; }

/* Mini Stats */
.mini-stats {
    display: flex;
    gap: 15px;
    margin-top: 10px;
    padding-top: 10px;
    border-top: 1px solid var(--gray-200);
}

.mini-stat {
    flex: 1;
    text-align: center;
}

.mini-stat-value {
    font-size: 18px;
    font-weight: 700;
    color: var(--gray-800);
}

.mini-stat-label {
    font-size: 11px;
    color: var(--gray-500);
}

/* Badges */
.badge {
    display: inline-block;
    padding: 3px 8px;
    border-radius: 12px;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.05em;
}

.badge-success {
    background: rgba(16, 185, 129, 0.1);
    color: var(--success-green);
    border: 1px solid rgba(16, 185, 129, 0.2);
}

.badge-warning {
    background: rgba(245, 158, 11, 0.1);
    color: var(--warning-orange);
    border: 1px solid rgba(245, 158, 11, 0.2);
}

.badge-danger {
    background: rgba(239, 68, 68, 0.1);
    color: var(--danger-red);
    border: 1px solid rgba(239, 68, 68, 0.2);
}

.badge-ai {
    background: rgba(139, 92, 246, 0.1);
    color: var(--ai-purple);
    border: 1px solid rgba(139, 92, 246, 0.2);
}

.badge-info {
    background: rgba(6, 182, 212, 0.1);
    color: var(--info-teal);
    border: 1px solid rgba(6, 182, 212, 0.2);
}

/* Empty States */
.empty-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 30px 15px;
    color: var(--gray-400);
    text-align: center;
}

.empty-state i {
    font-size: 32px;
    margin-bottom: 12px;
    opacity: 0.5;
}

.detail-view-section {
    margin: 2rem 0;
}

.detail-view-card {
    background: white;
    border-radius: 12px;
    padding: 1.5rem;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
}

.detail-view-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 1.5rem;
    padding-bottom: 1rem;
    border-bottom: 2px solid #f3f4f6;
}

.detail-view-header h3 {
    margin: 0;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 1.25rem;
}

.badge {
    padding: 0.25rem 0.75rem;
    border-radius: 9999px;
    font-size: 0.875rem;
    font-weight: 600;
}

.badge-amber {
    background: #fef3c7;
    color: #92400e;
}

.badge-red {
    background: #fee2e2;
    color: #991b1b;
}

.badge-blue {
    background: #dbeafe;
    color: #1e40af;
}

.badge-purple {
    background: #ede9fe;
    color: #5b21b6;
}

.detail-list {
    display: flex;
    flex-direction: column;
    gap: 1rem;
}

.detail-item {
    display: flex;
    align-items: center;
    gap: 1rem;
    padding: 1rem;
    background: #f9fafb;
    border-radius: 8px;
    border-left: 4px solid #3b82f6;
    transition: transform 0.2s ease;
}

.detail-item:hover {
    transform: translateX(4px);
    background: #f3f4f6;
}

.detail-item.overdue-item {
    border-left-color: #ef4444;
    background: #fef2f2;
}

.detail-item-icon {
    width: 40px;
    height: 40px;
    border-radius: 8px;
    background: #e0e7ff;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #3b82f6;
}

.overdue-item .detail-item-icon {
    background: #fee2e2;
    color: #ef4444;
}

.detail-item-content {
    flex: 1;
}

.detail-item-content h4 {
    margin: 0 0 0.5rem;
    font-size: 1rem;
}

.detail-item-meta {
    display: flex;
    gap: 1rem;
    flex-wrap: wrap;
}

.meta-item {
    display: flex;
    align-items: center;
    gap: 0.375rem;
    font-size: 0.875rem;
    color: #6b7280;
}

.overdue-badge {
    background: #fee2e2;
    color: #991b1b;
    padding: 0.25rem 0.5rem;
    border-radius: 4px;
    font-weight: 500;
}

.pending-badge {
    background: #fef3c7;
    color: #92400e;
    padding: 0.25rem 0.5rem;
    border-radius: 4px;
    font-weight: 500;
}

.quick-actions-section {
    margin: 2rem 0;
}

.quick-actions-section h3 {
    margin-bottom: 1.5rem;
    font-size: 1.5rem;
    color: #1e293b;
    font-weight: 600;
}

.quick-actions-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 1.5rem;
}

.quick-card {
    background: white;
    border-radius: 12px;
    padding: 1.5rem;
    display: flex;
    align-items: center;
    gap: 1rem;
    text-decoration: none;
    color: inherit;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
    transition: all 0.2s ease;
    border: 2px solid transparent;
}

.quick-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 8px 15px rgba(0,0,0,0.15);
    border-color: #e0e7ff;
}

.qa-icon {
    width: 50px;
    height: 50px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.5rem;
}

.qa-content {
    flex: 1;
}

.qa-content h4 {
    margin: 0 0 0.25rem;
    font-size: 1.1rem;
    color: #1e293b;
}

.qa-content p {
    margin: 0;
    font-size: 0.875rem;
    color: #6b7280;
}

.qa-arrow {
    color: #9ca3af;
    transition: transform 0.2s ease;
}

.quick-card:hover .qa-arrow {
    transform: translateX(4px);
    color: #3b82f6;
}

.qa-green {
    border-left: 4px solid #10b981;
}

.qa-green .qa-icon {
    background: #d1fae5;
    color: #10b981;
}

.qa-pink {
    border-left: 4px solid #ec4899;
}

.qa-pink .qa-icon {
    background: #fce7f3;
    color: #ec4899;
}

.qa-amber {
    border-left: 4px solid #f59e0b;
}

.qa-amber .qa-icon {
    background: #fef3c7;
    color: #f59e0b;
}

.qa-blue {
    border-left: 4px solid #3b82f6;
}

.qa-blue .qa-icon {
    background: #dbeafe;
    color: #3b82f6;
}

.qa-purple {
    border-left: 4px solid #8b5cf6;
}

.qa-purple .qa-icon {
    background: #ede9fe;
    color: #8b5cf6;
}

.dashboard-panels {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(450px, 1fr));
    gap: 1.5rem;
    margin-top: 2rem;
}

.panel-card {
    background: white;
    border-radius: 12px;
    padding: 1.5rem;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
    transition: box-shadow 0.2s ease;
}

.panel-card:hover {
    box-shadow: 0 8px 15px rgba(0,0,0,0.15);
}

.panel-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 1.5rem;
    padding-bottom: 1rem;
    border-bottom: 2px solid #f3f4f6;
}

.panel-header h3 {
    margin: 0;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 1.2rem;
    color: #1e293b;
}

.panel-badge {
    background: #e0e7ff;
    color: #3730a3;
    padding: 0.25rem 0.75rem;
    border-radius: 9999px;
    font-size: 0.875rem;
    font-weight: 600;
}

.panel-list {
    display: flex;
    flex-direction: column;
    gap: 1rem;
}

.panel-item {
    display: flex;
    align-items: center;
    gap: 1rem;
    padding: 1rem;
    background: #f9fafb;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
    transition: all 0.2s ease;
}

.panel-item:hover {
    background: #f3f4f6;
    border-color: #cbd5e1;
    transform: translateX(4px);
}

.panel-cover {
    width: 40px;
    height: 55px;
    object-fit: cover;
    border-radius: 4px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.panel-item-content {
    flex: 1;
}

.panel-item-content h4 {
    margin: 0 0 0.25rem;
    font-size: 0.95rem;
    color: #1e293b;
}

.panel-item-meta {
    display: flex;
    gap: 1rem;
    flex-wrap: wrap;
}

.panel-item-status {
    display: flex;
    align-items: center;
    gap: 0.375rem;
    padding: 0.25rem 0.75rem;
    border-radius: 9999px;
    font-size: 0.75rem;
    font-weight: 600;
}

.status-active {
    background: #d1fae5;
    color: #065f46;
}

.status-pending {
    background: #fef3c7;
    color: #92400e;
}

@media (max-width: 1200px) {
    .analytics-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 768px) {
    .dashboard-panels {
        grid-template-columns: 1fr;
    }
    
    .quick-actions-grid {
        grid-template-columns: 1fr;
    }
    
    .metric-grid {
        grid-template-columns: repeat(2, 1fr);
    }
    
    .analytics-kpi-grid {
        grid-template-columns: repeat(2, 1fr);
    }
    
    .stats-banner {
        flex-direction: column;
        gap: 1.5rem;
    }
    
    .dashboard-header {
        padding: 1.5rem;
    }
    
    .welcome-section h1 {
        font-size: 1.5rem;
    }
}

@media (max-width: 640px) {
    .analytics-grid {
        grid-template-columns: 1fr;
    }
    
    .analytics-table {
        display: block;
        overflow-x: auto;
    }
}
</style>

<div class="dashboard-header">
    <div class="welcome-section">
        <h1>Welcome back, <span class="welcome-name"><?= htmlspecialchars($user['name'] ?? $user['username']) ?></span></h1>
        <p class="welcome-subtitle"><?= date('l, F j, Y') ?></p>
    </div>
    
    <?php if ($isStaff): ?>
    <div class="stats-banner">
        <div class="stat-item">
            <span class="stat-number"><?= $totalBooks ?></span>
            <span class="stat-label">Total Books</span>
        </div>
        <div class="stat-item">
            <span class="stat-number"><?= $availableBooks ?></span>
            <span class="stat-label">Available</span>
        </div>
        <div class="stat-item">
            <span class="stat-number"><?= $totalMembers ?></span>
            <span class="stat-label">Members</span>
        </div>
    </div>
    <?php endif; ?>
</div>

<div class="metric-grid">
    <?php if ($isStaff): ?>
    <a href="manage_user.php" class="metric-link">
        <div class="metric-card metric-blue">
            <div class="metric-icon-container">
                <i class="fas fa-users metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $totalMembers ?></div>
                <div class="metric-title">Total Members</div>
            </div>
        </div>
    </a>
    
    <a href="issued_books.php" class="metric-link">
        <div class="metric-card metric-green">
            <div class="metric-icon-container">
                <i class="fas fa-book-reader metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $issuedBooksCount ?></div>
                <div class="metric-title">Currently Borrowed</div>
            </div>
        </div>
    </a>
    
    <a href="manage_books.php" class="metric-link">
        <div class="metric-card metric-red">
            <div class="metric-icon-container">
                <i class="fas fa-books metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $totalBooks ?></div>
                <div class="metric-title">Total Books</div>
            </div>
        </div>
    </a>
    
    <a href="issued_books.php?filter=overdue" class="metric-link">
        <div class="metric-card metric-amber">
            <div class="metric-icon-container">
                <i class="fas fa-clock metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $totalOverdueCount ?></div>
                <div class="metric-title">Overdue Books</div>
            </div>
        </div>
    </a>
    
    <a href="view_requested_books.php?status=approved" class="metric-link">
        <div class="metric-card metric-purple">
            <div class="metric-icon-container">
                <i class="fas fa-calendar-check metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $activeReservations ?></div>
                <div class="metric-title">Active Reservations</div>
            </div>
        </div>
    </a>
    
    <a href="view_requested_books.php?status=pending" class="metric-link">
        <div class="metric-card metric-rose">
            <div class="metric-icon-container">
                <i class="fas fa-hourglass-half metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $pendingRequests ?></div>
                <div class="metric-title">Pending Requests</div>
            </div>
        </div>
    </a>
    
    <?php else: ?>
    <a href="my_borrowed_books.php" class="metric-link">
        <div class="metric-card metric-amber">
            <div class="metric-icon-container">
                <i class="fas fa-book metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $borrowed ?></div>
                <div class="metric-title">My Borrowed Books</div>
            </div>
        </div>
    </a>
    
    <a href="my_borrowed_books.php?filter=overdue" class="metric-link">
        <div class="metric-card metric-rose">
            <div class="metric-icon-container">
                <i class="fas fa-exclamation-circle metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $overdue ?></div>
                <div class="metric-title">Overdue Books</div>
            </div>
        </div>
    </a>
    
    <a href="student_report.php" class="metric-link">
        <div class="metric-card metric-blue">
            <div class="metric-icon-container">
                <i class="fas fa-calendar-check metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $activeReservations ?></div>
                <div class="metric-title">My Reservations</div>
            </div>
        </div>
    </a>
    
    <a href="request_book.php" class="metric-link">
        <div class="metric-card metric-purple">
            <div class="metric-icon-container">
                <i class="fas fa-hourglass-start metric-icon"></i>
            </div>
            <div class="metric-content">
                <div class="metric-value"><?= $pendingReports ?></div>
                <div class="metric-title">Pending Reservations</div>
            </div>
        </div>
    </a>
    <?php endif; ?>
</div>

<?php if ($isStudent && isset($_GET['view'])): ?>
    <?php $view = strtolower($_GET['view']); ?>
    <div class="detail-view-section">
        <div class="detail-view-card">
            <?php switch ($view): 
                case 'borrowed': ?>
                    <div class="detail-view-header">
                        <h3><i class="fas fa-book"></i> My Borrowed Books</h3>
                        <span class="badge badge-amber"><?= $borrowed ?></span>
                    </div>
                    <?php 
                    $stmtV = $pdo->prepare('SELECT b.title, bl.borrowed_at, bl.due_date, bl.status FROM borrow_logs bl JOIN books b ON bl.book_id = b.id WHERE bl.patron_id = :pid AND bl.status = "borrowed" ORDER BY bl.borrowed_at DESC');
                    $stmtV->execute([':pid' => $patronId]);
                    $rows = $stmtV->fetchAll();
                    if (empty($rows)): ?>
                        <div class="empty-state">
                            <i class="fas fa-book"></i>
                            <h3>No borrowed books</h3>
                            <p>You have no borrowed books at the moment.</p>
                        </div>
                    <?php else: ?>
                        <div class="detail-list">
                            <?php foreach ($rows as $r): ?>
                                <div class="detail-item">
                                    <div class="detail-item-icon">
                                        <i class="fas fa-book-open"></i>
                                    </div>
                                    <div class="detail-item-content">
                                        <h4><?= htmlspecialchars($r['title']) ?></h4>
                                        <div class="detail-item-meta">
                                            <span class="meta-item">
                                                <i class="fas fa-calendar-alt"></i>
                                                Borrowed: <?= htmlspecialchars(date('M d, Y', strtotime($r['borrowed_at']))) ?>
                                            </span>
                                            <?php if (!empty($r['due_date'])): ?>
                                                <span class="meta-item">
                                                    <i class="fas fa-clock"></i>
                                                    Due: <?= htmlspecialchars(date('M d, Y', strtotime($r['due_date']))) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php break; ?>
                
                <?php case 'overdue': ?>
                    <div class="detail-view-header">
                        <h3><i class="fas fa-exclamation-circle"></i> Overdue Books</h3>
                        <span class="badge badge-red"><?= $overdue ?></span>
                    </div>
                    <?php 
                    $stmtV = $pdo->prepare('SELECT b.title, bl.borrowed_at, bl.due_date FROM borrow_logs bl JOIN books b ON bl.book_id = b.id WHERE bl.patron_id = :pid AND bl.status = "overdue" ORDER BY bl.due_date ASC');
                    $stmtV->execute([':pid' => $patronId]);
                    $rows = $stmtV->fetchAll();
                    if (empty($rows)): ?>
                        <div class="empty-state">
                            <i class="fas fa-check-circle"></i>
                            <h3>No overdue books</h3>
                            <p>Great! You have no overdue books.</p>
                        </div>
                    <?php else: ?>
                        <div class="detail-list">
                            <?php foreach ($rows as $r): ?>
                                <div class="detail-item overdue-item">
                                    <div class="detail-item-icon">
                                        <i class="fas fa-exclamation-triangle"></i>
                                    </div>
                                    <div class="detail-item-content">
                                        <h4><?= htmlspecialchars($r['title']) ?></h4>
                                        <div class="detail-item-meta">
                                            <span class="meta-item">
                                                <i class="fas fa-calendar-alt"></i>
                                                Borrowed: <?= htmlspecialchars(date('M d, Y', strtotime($r['borrowed_at']))) ?>
                                            </span>
                                            <span class="meta-item overdue-badge">
                                                <i class="fas fa-clock"></i>
                                                Due: <?= htmlspecialchars(date('M d, Y', strtotime($r['due_date']))) ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php break; ?>
                
                <?php case 'active': ?>
                    <div class="detail-view-header">
                        <h3><i class="fas fa-calendar-check"></i> My Active Reservations</h3>
                        <span class="badge badge-blue"><?= $activeReservations ?></span>
                    </div>
                    <?php 
                    $stmtV = $pdo->prepare('SELECT b.title, r.reserved_at FROM reservations r JOIN books b ON r.book_id = b.id WHERE r.patron_id = :pid AND r.status IN ("approved","active") ORDER BY r.reserved_at DESC');
                    $stmtV->execute([':pid' => $patronId]);
                    $rows = $stmtV->fetchAll();
                    if (empty($rows)): ?>
                        <div class="empty-state">
                            <i class="fas fa-info-circle"></i>
                            <h3>No active reservations</h3>
                            <p>No approved reservations found.</p>
                        </div>
                    <?php else: ?>
                        <div class="detail-list">
                            <?php foreach ($rows as $r): ?>
                                <div class="detail-item">
                                    <div class="detail-item-icon">
                                        <i class="fas fa-bookmark"></i>
                                    </div>
                                    <div class="detail-item-content">
                                        <h4><?= htmlspecialchars($r['title']) ?></h4>
                                        <div class="detail-item-meta">
                                            <span class="meta-item">
                                                <i class="fas fa-calendar-check"></i>
                                                Reserved: <?= htmlspecialchars(date('M d, Y', strtotime($r['reserved_at']))) ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php break; ?>
                
                <?php case 'pending': ?>
                    <div class="detail-view-header">
                        <h3><i class="fas fa-hourglass-start"></i> My Pending Reservations</h3>
                        <span class="badge badge-purple"><?= $pendingReports ?></span>
                    </div>
                    <?php 
                    $stmtV = $pdo->prepare('SELECT b.title, r.reserved_at FROM reservations r JOIN books b ON r.book_id = b.id WHERE r.patron_id = :pid AND r.status = "pending" ORDER BY r.reserved_at DESC');
                    $stmtV->execute([':pid' => $patronId]);
                    $rows = $stmtV->fetchAll();
                    if (empty($rows)): ?>
                        <div class="empty-state">
                            <i class="fas fa-check-circle"></i>
                            <h3>No pending reservations</h3>
                            <p>Reservation requests awaiting approval appear here.</p>
                        </div>
                    <?php else: ?>
                        <div class="detail-list">
                            <?php foreach ($rows as $r): ?>
                                <div class="detail-item">
                                    <div class="detail-item-icon">
                                        <i class="fas fa-clock"></i>
                                    </div>
                                    <div class="detail-item-content">
                                        <h4><?= htmlspecialchars($r['title']) ?></h4>
                                        <div class="detail-item-meta">
                                            <span class="meta-item">
                                                <i class="fas fa-calendar-alt"></i>
                                                Requested: <?= htmlspecialchars(date('M d, Y', strtotime($r['reserved_at']))) ?>
                                            </span>
                                            <span class="meta-item pending-badge">
                                                <i class="fas fa-hourglass-half"></i>
                                                Awaiting Approval
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php break; ?>
            <?php endswitch; ?>
        </div>
    </div>
<?php endif; ?>

<div class="quick-actions-section">
    <h3>Quick Actions</h3>
    <div class="quick-actions-grid">
        <?php if ($isStaff): ?>
        <!-- Staff Quick Actions -->
        <a class="quick-card qa-green" href="manage_books.php">
            <div class="qa-icon">
                <i class="fas fa-plus-circle"></i>
            </div>
            <div class="qa-content">
                <h4>Manage Book</h4>
                <p>Manage existing books in the library collection</p>
            </div>
            <div class="qa-arrow">
                <i class="fas fa-chevron-right"></i>
            </div>
        </a>
        
        <a class="quick-card qa-blue" href="issued_books.php">
            <div class="qa-icon">
                <i class="fas fa-exchange-alt"></i>
            </div>
            <div class="qa-content">
                <h4>Borrow/Return Book</h4>
                <p>Process book borrowing or return</p>
            </div>
            <div class="qa-arrow">
                <i class="fas fa-chevron-right"></i>
            </div>
        </a>
        
        <a class="quick-card qa-purple" href="manage_user.php">
            <div class="qa-icon">
                <i class="fas fa-user-plus"></i>
            </div>
            <div class="qa-content">
                <h4>Manage Users</h4>
                <p>Manage existing library members</p>
            </div>
            <div class="qa-arrow">
                <i class="fas fa-chevron-right"></i>
            </div>
        </a>
        
        <a class="quick-card qa-amber" href="view_requested_books.php?status=pending">
            <div class="qa-icon">
                <i class="fas fa-clock"></i>
            </div>
            <div class="qa-content">
                <h4>Pending Requests</h4>
                <p><?= $pendingRequests ?> book requests awaiting approval</p>
            </div>
            <div class="qa-arrow">
                <i class="fas fa-chevron-right"></i>
            </div>
        </a>
        
        <?php else: ?>
        <!-- Student Quick Actions -->
        <a class="quick-card qa-blue" href="books.php">
            <div class="qa-icon">
                <i class="fas fa-search"></i>
            </div>
            <div class="qa-content">
                <h4>Search Books</h4>
                <p>Find books in the library catalog</p>
            </div>
            <div class="qa-arrow">
                <i class="fas fa-chevron-right"></i>
            </div>
        </a>
        
        <a class="quick-card qa-green" href="request_book.php">
            <div class="qa-icon">
                <i class="fas fa-book-medical"></i>
            </div>
            <div class="qa-content">
                <h4>Request Book</h4>
                <p>Request a book to borrow</p>
            </div>
            <div class="qa-arrow">
                <i class="fas fa-chevron-right"></i>
            </div>
        </a>
        
        <a class="quick-card qa-amber" href="my_borrowed_books.php">
            <div class="qa-icon">
                <i class="fas fa-book-open"></i>
            </div>
            <div class="qa-content">
                <h4>My Borrowed Books</h4>
                <p>View and manage your borrowed books</p>
            </div>
            <div class="qa-arrow">
                <i class="fas fa-chevron-right"></i>
            </div>
        </a>
        
        <a class="quick-card qa-purple" href="student_report.php">
            <div class="qa-icon">
                <i class="fas fa-exclamation-triangle"></i>
            </div>
            <div class="qa-content">
                <h4>Report Lost/Damaged</h4>
                <p>Report lost or damaged books</p>
            </div>
            <div class="qa-arrow">
                <i class="fas fa-chevron-right"></i>
            </div>
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- ==================== REPORTS & ANALYTICS SECTION ==================== -->
<?php if ($isStaff): ?>
<div class="analytics-kpi-grid">
    <div class="kpi-card blue">
        <div class="kpi-icon"><i class="fas fa-book"></i></div>
        <div class="kpi-value"><?= number_format($kpis['total_books']) ?></div>
        <div class="kpi-label">Total Books</div>
    </div>

    <div class="kpi-card green">
        <div class="kpi-icon"><i class="fas fa-book-open"></i></div>
        <div class="kpi-value"><?= number_format($kpis['available_copies']) ?></div>
        <div class="kpi-label">Available Copies</div>
    </div>

    <div class="kpi-card orange">
        <div class="kpi-icon"><i class="fas fa-users"></i></div>
        <div class="kpi-value"><?= number_format($kpis['active_patrons']) ?></div>
        <div class="kpi-label">Active Students</div>
    </div>

    <div class="kpi-card purple">
        <div class="kpi-icon"><i class="fas fa-exchange-alt"></i></div>
        <div class="kpi-value"><?= number_format($kpis['active_borrows']) ?></div>
        <div class="kpi-label">Active Borrows</div>
    </div>

    <div class="kpi-card red">
        <div class="kpi-icon"><i class="fas fa-exclamation-triangle"></i></div>
        <div class="kpi-value"><?= number_format($totalOverdueCount) ?></div>
        <div class="kpi-label">Overdue Books</div>
    </div>

    <div class="kpi-card pink">
        <div class="kpi-icon"><i class="fas fa-money-bill-wave"></i></div>
        <div class="kpi-value">₱<?= number_format($kpis['monthly_fines'], 2) ?></div>
        <div class="kpi-label">Monthly Fines</div>
    </div>
</div>

<!-- AI Quick Stats -->
<div class="analytics-kpi-grid" style="margin-top: 5px;">
    <div class="kpi-card ai">
        <div class="kpi-icon"><i class="fas fa-robot"></i></div>
        <div class="kpi-value"><?= $aiStats['total_placements'] ?></div>
        <div class="kpi-label">AI Placements</div>
    </div>
    <div class="kpi-card ai">
        <div class="kpi-icon"><i class="fas fa-check-circle"></i></div>
        <div class="kpi-value"><?= $aiStats['accuracy'] ?>%</div>
        <div class="kpi-label">Accuracy</div>
    </div>
    <div class="kpi-card ai">
        <div class="kpi-icon"><i class="fas fa-chart-line"></i></div>
        <div class="kpi-value"><?= $aiStats['avg_confidence'] ?>%</div>
        <div class="kpi-label">Avg Confidence</div>
    </div>
    <div class="kpi-card ai">
        <div class="kpi-icon"><i class="fas fa-exclamation-circle"></i></div>
        <div class="kpi-value"><?= $aiStats['incorrect_placements'] ?></div>
        <div class="kpi-label">Misplacements</div>
    </div>
</div>

<!-- Analytics Grid -->
<div class="analytics-grid">
    <!-- Monthly Statistics -->
    <div class="analytics-panel">
        <div class="panel-header">
            <div class="panel-title">
                <i class="fas fa-chart-line"></i>
                <span>Monthly Activity (<?= $currentYear ?>)</span>
            </div>
        </div>
        <div class="panel-body">
            <div class="chart-container">
                <canvas id="monthlyChart"></canvas>
            </div>
        </div>
    </div>

    <!-- Book Categories -->
    <div class="analytics-panel">
        <div class="panel-header green">
            <div class="panel-title">
                <i class="fas fa-book"></i>
                <span>Book Categories</span>
            </div>
        </div>
        <div class="panel-body">
            <div class="chart-container">
                <canvas id="categoryChart"></canvas>
            </div>
        </div>
    </div>

    <!-- Most Borrowed Books -->
    <div class="analytics-panel">
        <div class="panel-header teal">
            <div class="panel-title">
                <i class="fas fa-star"></i>
                <span>Most Borrowed Books</span>
            </div>
            <div class="panel-subtitle">Top 20 All-time</div>
        </div>
        <div class="panel-body">
            <?php if (empty($mostBorrowedBooks)): ?>
                <div class="empty-state">
                    <i class="fas fa-book"></i>
                    <p>No borrowing records</p>
                </div>
            <?php else: ?>
                <table class="analytics-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Title</th>
                            <th class="text-right">Borrows</th>
                            <th class="text-center">Available</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($mostBorrowedBooks as $index => $row): ?>
                            <tr>
                                <td class="text-center">
                                    <span class="badge <?= $index < 3 ? 'badge-success' : 'badge-warning' ?>">
                                        <?= $index + 1 ?>
                                    </span>
                                </td>
                                <td>
                                    <div><strong><?= htmlspecialchars(substr($row['title'], 0, 30)) ?><?= strlen($row['title']) > 30 ? '...' : '' ?></strong></div>
                                    <small class="text-muted"><?= htmlspecialchars(substr($row['author'], 0, 20)) ?></small>
                                </td>
                                <td class="text-right">
                                    <strong><?= (int)$row['borrow_count'] ?></strong>
                                </td>
                                <td class="text-center">
                                    <span class="badge <?= $row['available_copies'] > 0 ? 'badge-success' : 'badge-danger' ?>">
                                        <?= (int)$row['available_copies'] ?>/<?= (int)$row['total_copies'] ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- Most Downloaded Ebooks -->
    <div class="analytics-panel">
        <div class="panel-header purple">
            <div class="panel-title">
                <i class="fas fa-file-pdf"></i>
                <span>Most Downloaded Ebooks</span>
            </div>
            <div class="panel-subtitle">Top 20 All-time</div>
        </div>
        <div class="panel-body">
            <?php if (empty($mostDownloadedEbooks)): ?>
                <div class="empty-state">
                    <i class="fas fa-file-pdf"></i>
                    <p>No ebook downloads</p>
                </div>
            <?php else: ?>
                <table class="analytics-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Title</th>
                            <th class="text-right">Downloads</th>
                            <th class="text-right">Views</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($mostDownloadedEbooks as $index => $row): ?>
                            <tr>
                                <td class="text-center">
                                    <span class="badge <?= $index < 3 ? 'badge-success' : 'badge-info' ?>">
                                        <?= $index + 1 ?>
                                    </span>
                                </td>
                                <td>
                                    <div><strong><?= htmlspecialchars(substr($row['title'], 0, 30)) ?><?= strlen($row['title']) > 30 ? '...' : '' ?></strong></div>
                                    <small class="text-muted"><?= htmlspecialchars(substr($row['author'], 0, 20)) ?></small>
                                </td>
                                <td class="text-right">
                                    <strong><?= (int)$row['download_count'] ?></strong>
                                </td>
                                <td class="text-right">
                                    <?= (int)$row['view_count'] ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- AI Placement Accuracy -->
    <div class="analytics-panel ai-panel">
        <div class="panel-header ai">
            <div class="panel-title">
                <i class="fas fa-robot"></i>
                <span>AI Placement Accuracy</span>
            </div>
        </div>
        <div class="panel-body">
            <div class="chart-container">
                <canvas id="aiAccuracyChart"></canvas>
            </div>
            <div class="mini-stats">
                <div class="mini-stat">
                    <div class="mini-stat-value"><?= $aiStats['correct_placements'] ?></div>
                    <div class="mini-stat-label">Correct</div>
                </div>
                <div class="mini-stat">
                    <div class="mini-stat-value"><?= $aiStats['incorrect_placements'] ?></div>
                    <div class="mini-stat-label">Incorrect</div>
                </div>
                <div class="mini-stat">
                    <div class="mini-stat-value"><?= $aiStats['total_placements'] ?></div>
                    <div class="mini-stat-label">Total</div>
                </div>
            </div>
        </div>
    </div>

    <!-- AI Insights -->
    <div class="analytics-panel ai-panel">
        <div class="panel-header ai">
            <div class="panel-title">
                <i class="fas fa-map-marker-alt"></i>
                <span>AI Insights</span>
            </div>
        </div>
        <div class="panel-body">
            <?php if (!empty($misplacementHotspots)): ?>
            <div style="margin-bottom: 15px;">
                <h4 style="font-size: 13px; color: var(--gray-600); margin: 0 0 10px 0;">
                    <i class="fas fa-exclamation-triangle" style="color: var(--danger-red);"></i> Misplacement Hotspots
                </h4>
                <?php foreach ($misplacementHotspots as $hotspot): ?>
                <div style="margin-bottom: 8px;">
                    <div style="display: flex; justify-content: space-between; font-size: 12px;">
                        <span>Section <?= htmlspecialchars($hotspot['current_section']) ?></span>
                        <span class="badge badge-danger"><?= (int)$hotspot['misplaced_count'] ?> misplacements</span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (!empty($categoryAccuracy)): ?>
            <div>
                <h4 style="font-size: 13px; color: var(--gray-600); margin: 0 0 10px 0;">
                    <i class="fas fa-check-circle" style="color: var(--success-green);"></i> Top Performing Categories
                </h4>
                <?php foreach ($categoryAccuracy as $cat): 
                    $total = isset($cat['total_placements']) ? (int)$cat['total_placements'] : 0;
                    $correct = isset($cat['correct_placements']) ? (int)$cat['correct_placements'] : 0;
                    $catAccuracy = $total > 0 ? round(($correct / $total) * 100, 1) : 0;
                ?>
                <div style="margin-bottom: 8px;">
                    <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 3px;">
                        <span><?= htmlspecialchars($cat['category_name'] ?? 'Unknown') ?></span>
                        <span><?= $catAccuracy ?>%</span>
                    </div>
                    <div class="progress-bar-container">
                        <div class="progress-bar ai-accuracy" style="width: <?= $catAccuracy ?>%;"></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Overdue Books -->
    <div class="analytics-panel">
        <div class="panel-header red">
            <div class="panel-title">
                <i class="fas fa-exclamation-triangle"></i>
                <span>Overdue Books</span>
            </div>
        </div>
        <div class="panel-body">
            <?php if (empty($overdueRows)): ?>
                <div class="empty-state">
                    <i class="fas fa-check-circle"></i>
                    <p>No overdue books</p>
                </div>
            <?php else: ?>
                <table class="analytics-table">
                    <thead>
                        <tr>
                            <th>Book</th>
                            <th class="text-right">Days</th>
                            <th class="text-right">Fine</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($overdueRows as $row): ?>
                            <tr>
                                <td>
                                    <div><strong><?= htmlspecialchars(substr($row['title'], 0, 25)) ?><?= strlen($row['title']) > 25 ? '...' : '' ?></strong></div>
                                    <small class="text-muted"><?= htmlspecialchars($row['borrower']) ?> • Due: <?= $row['due_date'] ?></small>
                                </td>
                                <td class="text-right">
                                    <span class="badge badge-danger">
                                        <?= (int)$row['days_overdue'] ?>d
                                    </span>
                                </td>
                                <td class="text-right">
                                    <strong>₱<?= htmlspecialchars($row['fine']) ?></strong>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- Top Students -->
    <div class="analytics-panel">
        <div class="panel-header orange">
            <div class="panel-title">
                <i class="fas fa-user-friends"></i>
                <span>Top Students</span>
            </div>
        </div>
        <div class="panel-body">
            <?php if (empty($topPatrons)): ?>
                <div class="empty-state">
                    <i class="fas fa-users"></i>
                    <p>No students data</p>
                </div>
            <?php else: ?>
                <table class="analytics-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Name</th>
                            <th class="text-right">Borrows</th>
                            <th class="text-right">Overdue</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($topPatrons as $index => $patron): ?>
                            <tr>
                                <td class="text-center">
                                    <span class="badge <?= $index < 3 ? 'badge-success' : 'badge-warning' ?>">
                                        <?= $index + 1 ?>
                                    </span>
                                </td>
                                <td>
                                    <div><?= htmlspecialchars(substr($patron['name'], 0, 20)) ?></div>
                                    <small class="text-muted">ID: <?= htmlspecialchars($patron['library_id']) ?></small>
                                </td>
                                <td class="text-right">
                                    <strong><?= (int)$patron['total_borrows'] ?></strong>
                                </td>
                                <td class="text-right">
                                    <span class="badge <?= $patron['overdue_count'] > 0 ? 'badge-danger' : 'badge-success' ?>">
                                        <?= (int)$patron['overdue_count'] ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- Book Condition -->
    <div class="analytics-panel">
        <div class="panel-header purple">
            <div class="panel-title">
                <i class="fas fa-clipboard-check"></i>
                <span>Book Condition</span>
            </div>
        </div>
        <div class="panel-body">
            <?php if (empty($conditionData)): ?>
                <div class="empty-state">
                    <i class="fas fa-book"></i>
                    <p>No condition data</p>
                </div>
            <?php else: ?>
                <div class="chart-container">
                    <canvas id="conditionChart"></canvas>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="dashboard-panels">
    <div class="panel-card">
        <div class="panel-header">
            <h3><i class="fas fa-calendar-check"></i> <?= $isStaff ? 'Active Reservations' : 'My Active Reservations' ?></h3>
            <span class="panel-badge"><?= count($activeReservationsList) ?></span>
        </div>
        <?php if (empty($activeReservationsList)): ?>
            <div class="empty-state">
                <i class="fas fa-info-circle"></i>
                <h3>No active reservations</h3>
                <p>New reservations will appear here</p>
            </div>
        <?php else: ?>
            <div class="panel-list">
                <?php foreach ($activeReservationsList as $r): ?>
                    <?php
                    $cat = strtolower($r['category'] ?? '');
                    switch ($cat) {
                        case 'history':
                            $cover = 'assets/book_covers/history.png';
                            break;
                        case 'physical education':
                        case 'physical education ':
                        case 'physical education/pe':
                        case 'pe':
                            $cover = 'assets/book_covers/pe.png';
                            break;
                        case 'physics':
                            $cover = 'assets/book_covers/physics.png';
                            break;
                        case 'mathematics':
                            $cover = 'assets/book_covers/math.png';
                            break;
                        case 'programming':
                            $cover = 'assets/book_covers/programming.png';
                            break;
                        case 'dictionary':
                        case 'reference':
                            $cover = 'assets/book_covers/dictionary.png';
                            break;
                        default:
                            $cover = APP_LOGO_URL;
                            break;
                    }
                    ?>
                    <div class="panel-item">
                        <img src="<?= htmlspecialchars($cover) ?>" alt="Cover" class="panel-cover" onerror="this.src='<?= APP_LOGO_URL ?>'" />
                        <div class="panel-item-content">
                            <h4><?= htmlspecialchars($r['book']) ?></h4>
                            <div class="panel-item-meta">
                                <?php if (isset($r['patron']) && $isStaff): ?>
                                    <span class="meta-item">
                                        <i class="fas fa-user"></i>
                                        <?= htmlspecialchars($r['patron']) ?>
                                    </span>
                                <?php endif; ?>
                                <span class="meta-item">
                                    <i class="fas fa-calendar-alt"></i>
                                    <?= htmlspecialchars(date('M d, Y', strtotime($r['reserved_at']))) ?>
                                </span>
                            </div>
                        </div>
                        <div class="panel-item-status status-active">
                            <i class="fas fa-check-circle"></i>
                            Active
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    
    <div class="panel-card">
        <div class="panel-header">
            <h3><i class="fas fa-hourglass-half"></i> <?= $isStaff ? 'Pending Reservations' : 'My Pending Reservations' ?></h3>
            <span class="panel-badge"><?= count($pendingReportsList) ?></span>
        </div>
        <?php if (empty($pendingReportsList)): ?>
            <div class="empty-state">
                <i class="fas fa-check-circle"></i>
                <h3>No pending reservations</h3>
                <p><?= $isStaff ? 'Reservation requests awaiting approval' : 'Your reservation requests awaiting approval' ?></p>
            </div>
        <?php else: ?>
            <div class="panel-list">
                <?php foreach ($pendingReportsList as $r): ?>
                    <?php
                    $cat = strtolower($r['category'] ?? '');
                    switch ($cat) {
                        case 'history':
                            $cover = 'assets/book_covers/history.png';
                            break;
                        case 'physical education':
                        case 'physical education ':
                        case 'physical education/pe':
                        case 'pe':
                            $cover = 'assets/book_covers/pe.png';
                            break;
                        case 'physics':
                            $cover = 'assets/book_covers/physics.png';
                            break;
                        case 'mathematics':
                            $cover = 'assets/book_covers/math.png';
                            break;
                        case 'programming':
                            $cover = 'assets/book_covers/programming.png';
                            break;
                        case 'dictionary':
                        case 'reference':
                            $cover = 'assets/book_covers/dictionary.png';
                            break;
                        default:
                            $cover = APP_LOGO_URL;
                            break;
                    }
                    ?>
                    <div class="panel-item">
                        <img src="<?= htmlspecialchars($cover) ?>" alt="Cover" class="panel-cover" onerror="this.src='<?= APP_LOGO_URL ?>'" />
                        <div class="panel-item-content">
                            <h4><?= htmlspecialchars($r['book']) ?></h4>
                            <div class="panel-item-meta">
                                <?php if (isset($r['patron']) && $isStaff): ?>
                                    <span class="meta-item">
                                        <i class="fas fa-user"></i>
                                        <?= htmlspecialchars($r['patron']) ?>
                                    </span>
                                <?php endif; ?>
                                <span class="meta-item">
                                    <i class="fas fa-calendar-alt"></i>
                                    <?= htmlspecialchars(date('M d, Y', strtotime($r['reserved_at']))) ?>
                                </span>
                            </div>
                        </div>
                        <div class="panel-item-status status-pending">
                            <i class="fas fa-clock"></i>
                            Pending
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Load Chart.js -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
// Prepare data from PHP
const monthLabels = <?= json_encode($monthLabels) ?>;
const borrowCounts = <?= json_encode($borrowCounts) ?>;
const returnCounts = <?= json_encode($returnCounts) ?>;
const reservationCounts = <?= json_encode($reservationCounts) ?>;
const categoryLabels = <?= json_encode($catLabels) ?>;
const categoryCounts = <?= json_encode($catCounts) ?>;
const categoryColors = <?= json_encode(array_slice($catColors, 0, count($catLabels))) ?>;
const conditionData = <?= json_encode($conditionData) ?>;
const aiMonthLabels = <?= json_encode($aiMonthLabels) ?>;
const aiAccuracyData = <?= json_encode($aiAccuracyData) ?>;
const aiPlacementData = <?= json_encode($aiPlacementData) ?>;

// Only initialize charts if elements exist
document.addEventListener('DOMContentLoaded', function() {
    // Monthly Statistics Chart
    const monthlyCtx = document.getElementById('monthlyChart');
    if (monthlyCtx) {
        new Chart(monthlyCtx.getContext('2d'), {
            type: 'line',
            data: {
                labels: monthLabels,
                datasets: [
                    {
                        label: 'Borrowings',
                        data: borrowCounts,
                        borderColor: '#3B82F6',
                        backgroundColor: 'rgba(59, 130, 246, 0.1)',
                        borderWidth: 2,
                        tension: 0.4,
                        fill: true
                    },
                    {
                        label: 'Returns',
                        data: returnCounts,
                        borderColor: '#10B981',
                        backgroundColor: 'rgba(16, 185, 129, 0.1)',
                        borderWidth: 2,
                        tension: 0.4,
                        fill: true
                    },
                    {
                        label: 'Reservations',
                        data: reservationCounts,
                        borderColor: '#8B5CF6',
                        backgroundColor: 'rgba(139, 92, 246, 0.1)',
                        borderWidth: 2,
                        tension: 0.4,
                        fill: true
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                        labels: {
                            padding: 10,
                            font: { size: 11 }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#6b7280', font: { size: 10 } }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: 'rgba(0, 0, 0, 0.05)' },
                        ticks: { color: '#6b7280', precision: 0, font: { size: 10 } }
                    }
                }
            }
        });
    }

    // Category Distribution Chart
    const categoryCtx = document.getElementById('categoryChart');
    if (categoryCtx) {
        new Chart(categoryCtx.getContext('2d'), {
            type: 'doughnut',
            data: {
                labels: categoryLabels,
                datasets: [{
                    data: categoryCounts,
                    backgroundColor: categoryColors,
                    borderWidth: 1,
                    borderColor: '#ffffff'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                plugins: {
                    legend: {
                        position: 'right',
                        labels: {
                            padding: 8,
                            font: { size: 10 }
                        }
                    }
                }
            }
        });
    }

    // AI Accuracy Chart
    const aiCtx = document.getElementById('aiAccuracyChart');
    if (aiCtx) {
        new Chart(aiCtx.getContext('2d'), {
            type: 'line',
            data: {
                labels: aiMonthLabels,
                datasets: [
                    {
                        label: 'Accuracy %',
                        data: aiAccuracyData,
                        borderColor: '#8B5CF6',
                        backgroundColor: 'rgba(139, 92, 246, 0.1)',
                        borderWidth: 2,
                        tension: 0.4,
                        fill: true,
                        yAxisID: 'y'
                    },
                    {
                        label: 'Placements',
                        data: aiPlacementData,
                        borderColor: '#6366F1',
                        backgroundColor: 'rgba(99, 102, 241, 0.1)',
                        borderWidth: 2,
                        tension: 0.4,
                        fill: true,
                        yAxisID: 'y1'
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                        labels: {
                            padding: 10,
                            font: { size: 11 }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#6b7280', font: { size: 10 } }
                    },
                    y: {
                        beginAtZero: true,
                        max: 100,
                        grid: { color: 'rgba(0, 0, 0, 0.05)' },
                        ticks: { 
                            color: '#6b7280', 
                            callback: function(value) { return value + '%'; }, 
                            font: { size: 10 } 
                        }
                    },
                    y1: {
                        beginAtZero: true,
                        position: 'right',
                        grid: { display: false },
                        ticks: { color: '#6b7280', font: { size: 10 } }
                    }
                }
            }
        });
    }

    // Condition Chart
    const conditionCtx = document.getElementById('conditionChart');
    if (conditionCtx && conditionData.length > 0) {
        const conditionLabels = conditionData.map(item => {
            const condition = item.book_condition;
            return condition ? condition.charAt(0).toUpperCase() + condition.slice(1) : 'Unknown';
        });
        const conditionCounts = conditionData.map(item => parseInt(item.count) || 0);
        
        const conditionColors = conditionData.map(item => {
            const condition = item.book_condition;
            switch(condition) {
                case 'new': return '#10B981';
                case 'good': return '#3B82F6';
                case 'fair': return '#F59E0B';
                case 'poor': return '#EF4444';
                case 'damaged': return '#DC2626';
                case 'lost': return '#7C3AED';
                default: return '#6B7280';
            }
        });
        
        new Chart(conditionCtx.getContext('2d'), {
            type: 'bar',
            data: {
                labels: conditionLabels,
                datasets: [{
                    data: conditionCounts,
                    backgroundColor: conditionColors,
                    borderColor: conditionColors.map(color => color + 'CC'),
                    borderWidth: 1,
                    borderRadius: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#6b7280', font: { size: 10 } }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: 'rgba(0, 0, 0, 0.05)' },
                        ticks: { color: '#6b7280', precision: 0, font: { size: 10 } }
                    }
                }
            }
        });
    }
});
</script>

<?php include __DIR__ . '/_footer.php'; ?>