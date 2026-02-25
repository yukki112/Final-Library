<?php
// Reports & Analytics module - Complete with AI Analytics
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();
$user = current_user();

if (!in_array($user['role'], ['admin','librarian','assistant'], true)) {
    header('Location: dashboard.php');
    exit;
}

$pdo = DB::conn();

// ------------------------------------------------------------------
// 1. KEY PERFORMANCE INDICATORS (KPIs)
// ------------------------------------------------------------------
$kpis = [];

$stmt = $pdo->query('SELECT COUNT(*) as count FROM books WHERE is_active = 1');
$kpis['total_books'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as count FROM book_copies WHERE status = "available" AND is_active = 1');
$kpis['available_copies'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as count FROM patrons WHERE status = "active"');
$kpis['active_patrons'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as count FROM borrow_logs WHERE status IN ("borrowed", "overdue")');
$kpis['active_borrows'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query('SELECT COUNT(*) as count FROM borrow_logs WHERE status = "overdue"');
$kpis['overdue_books'] = (int)$stmt->fetchColumn();

$currentMonth = date('Y-m');
$stmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0) as total FROM receipts WHERE DATE_FORMAT(payment_date, "%Y-%m") = :month AND status = "paid"');
$stmt->execute([':month' => $currentMonth]);
$kpis['monthly_fines'] = (float)$stmt->fetchColumn();

// ------------------------------------------------------------------
// 2. AI ANALYTICS - Placement Accuracy
// ------------------------------------------------------------------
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

// FIXED: Category-wise AI accuracy - Using correct column aliases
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

// ------------------------------------------------------------------
// 3. MOST BORROWED BOOKS (All-time Top 20)
// ------------------------------------------------------------------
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

// ------------------------------------------------------------------
// 4. MOST DOWNLOADED EBOOKS (All-time Top 20)
// ------------------------------------------------------------------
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

// ------------------------------------------------------------------
// 5. MONTHLY STATISTICS
// ------------------------------------------------------------------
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

// ------------------------------------------------------------------
// 6. BOOK CATEGORIES DISTRIBUTION
// ------------------------------------------------------------------
$stmtCat = $pdo->query('SELECT category, COUNT(*) AS count FROM books WHERE is_active = 1 GROUP BY category ORDER BY count DESC');
$catLabels = [];
$catCounts = [];
$catColors = ['#3B82F6', '#10B981', '#F59E0B', '#EF4444', '#8B5CF6', '#EC4899', '#06B6D4', '#F97316'];
$colorIndex = 0;
$categoryResults = $stmtCat->fetchAll();
foreach ($categoryResults as $row) {
    $catLabels[] = $row['category'] ?: 'Uncategorised';
    $catCounts[] = (int)$row['count'];
    $colorIndex++;
}

// ------------------------------------------------------------------
// 7. OVERDUE BOOKS
// ------------------------------------------------------------------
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

// ------------------------------------------------------------------
// 8. TOP PATRONS (Most Active Borrowers)
// ------------------------------------------------------------------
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

// ------------------------------------------------------------------
// 9. BOOK CONDITION STATISTICS
// ------------------------------------------------------------------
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

.analytics-container {
    max-width: 1400px;
    margin: 0 auto;
    padding: 15px;
}

.analytics-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    padding-bottom: 15px;
    border-bottom: 1px solid var(--gray-200);
}

.analytics-header h1 {
    font-size: 22px;
    font-weight: 700;
    color: var(--gray-800);
    margin: 0;
}

.analytics-header h1 i {
    color: var(--primary-blue);
    margin-right: 10px;
}

.export-buttons {
    display: flex;
    gap: 8px;
}

.export-btn {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 15px;
    border: 1px solid var(--gray-300);
    border-radius: 6px;
    background: white;
    color: var(--gray-700);
    font-weight: 500;
    cursor: pointer;
    transition: all 0.2s ease;
    font-size: 13px;
}

.export-btn:hover {
    background: var(--gray-50);
    border-color: var(--gray-400);
    transform: translateY(-1px);
}

/* Tabs Navigation */
.analytics-tabs {
    display: flex;
    gap: 2px;
    background: var(--gray-100);
    border-radius: 8px;
    padding: 4px;
    margin-bottom: 20px;
    overflow-x: auto;
    scrollbar-width: none;
}

.analytics-tabs::-webkit-scrollbar {
    display: none;
}

.tab-btn {
    flex: 1;
    min-width: 120px;
    padding: 12px 15px;
    border: none;
    background: transparent;
    color: var(--gray-600);
    font-weight: 500;
    cursor: pointer;
    transition: all 0.2s ease;
    border-radius: 6px;
    font-size: 14px;
    text-align: center;
    white-space: nowrap;
}

.tab-btn:hover {
    background: var(--gray-200);
    color: var(--gray-800);
}

.tab-btn.active {
    background: white;
    color: var(--primary-blue);
    box-shadow: 0 1px 3px rgba(0,0,0,0.1);
}

.tab-btn i {
    margin-right: 6px;
    font-size: 14px;
}

/* AI Tab Styles */
.tab-btn.ai-tab {
    background: linear-gradient(135deg, var(--ai-purple), var(--ai-indigo));
    color: white;
    font-weight: 600;
}

.tab-btn.ai-tab:hover {
    opacity: 0.9;
}

.tab-btn.ai-tab.active {
    background: white;
    color: var(--ai-purple);
    box-shadow: 0 2px 8px rgba(139, 92, 246, 0.3);
}

/* KPI Cards Grid - Compact */
.kpi-grid {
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

.kpi-change {
    font-size: 11px;
    margin-top: 6px;
    display: flex;
    align-items: center;
    gap: 3px;
}

.kpi-change.positive { color: var(--success-green); }
.kpi-change.negative { color: var(--danger-red); }

/* Analytics Grid - Compact */
.analytics-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
    gap: 15px;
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

/* Chart Containers - Smaller */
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

/* Tables - Compact */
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

/* Responsive */
@media (max-width: 1200px) {
    .analytics-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 768px) {
    .analytics-header {
        flex-direction: column;
        gap: 12px;
        text-align: center;
    }
    
    .export-buttons {
        width: 100%;
        justify-content: center;
        flex-wrap: wrap;
    }
    
    .kpi-grid {
        grid-template-columns: repeat(2, 1fr);
    }
    
    .analytics-tabs {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
    
    .tab-btn {
        min-width: 100px;
        padding: 10px 12px;
        font-size: 13px;
    }
}

@media (max-width: 640px) {
    .kpi-grid {
        grid-template-columns: 1fr;
    }
    
    .analytics-grid {
        grid-template-columns: 1fr;
    }
    
    .analytics-table {
        display: block;
        overflow-x: auto;
    }
    
    .panel-header {
        flex-direction: column;
        gap: 8px;
        text-align: center;
    }
    
    .panel-subtitle {
        display: none;
    }
}
</style>

<div class="analytics-container">
    <!-- Header -->
    <div class="analytics-header">
        <h1><i class="fas fa-chart-bar"></i> Analytics Dashboard</h1>
        <div class="export-buttons">
            <button class="export-btn" onclick="window.print()">
                <i class="fas fa-print"></i> Print
            </button>
            <button class="export-btn" onclick="exportExcel()">
                <i class="fas fa-file-excel"></i> Excel
            </button>
            <button class="export-btn" onclick="exportPDF()">
                <i class="fas fa-file-pdf"></i> PDF
            </button>
        </div>
    </div>

    <!-- Tabs Navigation -->
    <div class="analytics-tabs">
        <button class="tab-btn active" data-tab="overview">
            <i class="fas fa-tachometer-alt"></i> Overview
        </button>
        <button class="tab-btn" data-tab="books">
            <i class="fas fa-book"></i> Books
        </button>
        <button class="tab-btn" data-tab="ebooks">
            <i class="fas fa-file-pdf"></i> E-Books
        </button>
        <button class="tab-btn" data-tab="patrons">
            <i class="fas fa-users"></i> Students
        </button>
        <button class="tab-btn" data-tab="fines">
            <i class="fas fa-money-bill"></i> Fines
        </button>
        <button class="tab-btn" data-tab="activity">
            <i class="fas fa-chart-line"></i> Activity
        </button>
        <button class="tab-btn ai-tab" data-tab="ai">
            <i class="fas fa-robot"></i> AI Analytics
        </button>
    </div>

    <!-- KPI Cards -->
    <div class="kpi-grid">
        <div class="kpi-card blue">
            <div class="kpi-icon"><i class="fas fa-book"></i></div>
            <div class="kpi-value"><?= number_format($kpis['total_books']) ?></div>
            <div class="kpi-label">Total Books</div>
        </div>

        <div class="kpi-card green">
            <div class="kpi-icon"><i class="fas fa-book-open"></i></div>
            <div class="kpi-value"><?= number_format($kpis['available_copies']) ?></div>
            <div class="kpi-label">Available</div>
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
            <div class="kpi-value"><?= number_format($kpis['overdue_books']) ?></div>
            <div class="kpi-label">Overdue</div>
        </div>

        <div class="kpi-card pink">
            <div class="kpi-icon"><i class="fas fa-money-bill-wave"></i></div>
            <div class="kpi-value">₱<?= number_format($kpis['monthly_fines'], 2) ?></div>
            <div class="kpi-label">Monthly Fines</div>
        </div>
    </div>

    <!-- AI Quick Stats - Always Visible -->
    <div class="kpi-grid" style="margin-top: 5px;">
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

    <!-- Main Analytics Grid - All Panels -->
    <div class="analytics-grid" id="analyticsPanels">
        <!-- Monthly Statistics -->
        <div class="analytics-panel" data-tab-group="overview activity">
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
        <div class="analytics-panel" data-tab-group="overview books">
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
        <div class="analytics-panel" data-tab-group="overview books activity">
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
        <div class="analytics-panel" data-tab-group="overview ebooks">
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
        <div class="analytics-panel ai-panel" data-tab-group="overview ai">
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

        <!-- AI Hotspots & Category Accuracy -->
        <div class="analytics-panel ai-panel" data-tab-group="overview ai">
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
        <div class="analytics-panel" data-tab-group="overview patrons fines">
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
        <div class="analytics-panel" data-tab-group="overview patrons">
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
                        <p>No Students data</p>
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
        <div class="analytics-panel" data-tab-group="overview books">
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

// Monthly Statistics Chart
const monthlyCtx = document.getElementById('monthlyChart').getContext('2d');
const monthlyChart = new Chart(monthlyCtx, {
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

// Category Distribution Chart
const categoryCtx = document.getElementById('categoryChart').getContext('2d');
const categoryChart = new Chart(categoryCtx, {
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

// AI Accuracy Chart
const aiCtx = document.getElementById('aiAccuracyChart').getContext('2d');
new Chart(aiCtx, {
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
                ticks: { color: '#6b7280', callback: function(value) { return value + '%'; }, font: { size: 10 } }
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

// Condition Chart
if (conditionData.length > 0) {
    const conditionCtx = document.getElementById('conditionChart').getContext('2d');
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
    
    new Chart(conditionCtx, {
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

// Tab functionality
document.querySelectorAll('.tab-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        // Update active tab
        document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
        this.classList.add('active');
        
        // Get tab name
        const tabName = this.getAttribute('data-tab');
        
        // Show/hide panels based on tab
        const panels = document.querySelectorAll('.analytics-panel');
        panels.forEach(panel => {
            const panelTabGroups = panel.getAttribute('data-tab-group') || '';
            
            if (tabName === 'overview') {
                panel.style.display = 'flex';
            } else {
                panel.style.display = panelTabGroups.includes(tabName) ? 'flex' : 'none';
            }
        });
    });
});

// Export Functions
function exportExcel() {
    const data = [
        ['Library Analytics Report', 'Generated on: ' + new Date().toLocaleDateString()],
        [],
        ['Total Books', '<?= $kpis['total_books'] ?>'],
        ['Available Copies', '<?= $kpis['available_copies'] ?>'],
        ['Active Students', '<?= $kpis['active_patrons'] ?>'],
        ['Active Borrows', '<?= $kpis['active_borrows'] ?>'],
        ['Overdue Books', '<?= $kpis['overdue_books'] ?>'],
        ['Monthly Fines', '₱<?= number_format($kpis['monthly_fines'], 2) ?>'],
        [],
        ['AI Analytics'],
        ['Total Placements', '<?= $aiStats['total_placements'] ?>'],
        ['Accuracy', '<?= $aiStats['accuracy'] ?>%'],
        ['Avg Confidence', '<?= $aiStats['avg_confidence'] ?>%'],
        [],
        ['Most Borrowed Books'],
        ['Title', 'Author', 'Borrow Count']
        <?php foreach ($mostBorrowedBooks as $row): ?>
        ,['<?= addslashes($row['title']) ?>', '<?= addslashes($row['author']) ?>', '<?= $row['borrow_count'] ?>']
        <?php endforeach; ?>,
        [],
        ['Most Downloaded Ebooks'],
        ['Title', 'Author', 'Downloads', 'Views']
        <?php foreach ($mostDownloadedEbooks as $row): ?>
        ,['<?= addslashes($row['title']) ?>', '<?= addslashes($row['author']) ?>', '<?= $row['download_count'] ?>', '<?= $row['view_count'] ?>']
        <?php endforeach; ?>
    ];
    
    const csvContent = data.map(row => row.join(',')).join('\n');
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', `analytics_${new Date().toISOString().slice(0,10)}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

function exportPDF() {
    alert('PDF export would require server-side library.');
}
</script>

<?php include __DIR__ . '/_footer.php'; ?>