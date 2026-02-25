<?php
// read_ebook.php - eBook Reader with Custom PDF Controls
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();

$pdo = DB::conn();
$user = current_user();

$ebook_id = intval($_GET['id'] ?? 0);

if (!$ebook_id) {
    header('Location: student_ebooks.php');
    exit;
}

// Get the user's patron_id from users table
$userStmt = $pdo->prepare('SELECT patron_id FROM users WHERE id = ?');
$userStmt->execute([$user['id']]);
$userData = $userStmt->fetch(PDO::FETCH_ASSOC);
$patron_id = $userData['patron_id'] ?? null;

// If patron_id is null, try to get it from patrons table using library_id
if (!$patron_id && !empty($user['student_id'])) {
    $patronStmt = $pdo->prepare('SELECT id FROM patrons WHERE library_id = ?');
    $patronStmt->execute([$user['student_id']]);
    $patron = $patronStmt->fetch(PDO::FETCH_ASSOC);
    $patron_id = $patron['id'] ?? null;
}

// Handle access request BEFORE checking access
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_access'])) {
    $request_ebook_id = intval($_POST['ebook_id']);
    
    // Get ebook details
    $ebookStmt = $pdo->prepare('SELECT * FROM ebooks WHERE id = ? AND is_active = 1');
    $ebookStmt->execute([$request_ebook_id]);
    $ebook = $ebookStmt->fetch();
    
    if (!$ebook) {
        header('Location: read_ebook.php?id=' . $ebook_id . '&error=ebook_not_found');
        exit;
    }
    
    if ($ebook['access_type'] == 'free') {
        header('Location: read_ebook.php?id=' . $ebook_id . '&error=free_ebook');
        exit;
    }
    
    // Check if already requested
    $checkStmt = $pdo->prepare('
        SELECT id FROM ebook_requests 
        WHERE ebook_id = ? AND username = ? AND status IN ("pending", "approved")
    ');
    $checkStmt->execute([$request_ebook_id, $user['username']]);
    
    if ($checkStmt->fetch()) {
        header('Location: read_ebook.php?id=' . $ebook_id . '&error=already_requested');
        exit;
    }
    
    // Insert request with patron_id or NULL
    $stmt = $pdo->prepare('
        INSERT INTO ebook_requests (ebook_id, patron_id, username, request_date, status)
        VALUES (?, ?, ?, NOW(), "pending")
    ');
    $stmt->execute([
        $request_ebook_id, 
        $patron_id, // Can be NULL
        $user['username']
    ]);
    
    $request_id = $pdo->lastInsertId();
    
    // Send notification to admins
    $notifStmt = $pdo->prepare('
        INSERT INTO notifications (role_target, type, message, meta, created_at)
        VALUES ("admin", "ebook_request", 
               CONCAT("New ebook access request from ", ?),
               ?, NOW())
    ');
    $notifStmt->execute([
        $user['name'] ?? $user['username'],
        json_encode([
            'request_id' => $request_id,
            'patron_id' => $patron_id,
            'ebook_id' => $request_ebook_id,
            'ebook_title' => $ebook['title']
        ])
    ]);
    
    // Log the request
    $auditStmt = $pdo->prepare('
        INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
        VALUES (?, "create", "ebook_requests", ?, ?, NOW())
    ');
    $auditStmt->execute([
        $user['id'],
        $request_id,
        json_encode([
            'ebook_title' => $ebook['title'],
            'access_type' => $ebook['access_type']
        ])
    ]);
    
    header('Location: read_ebook.php?id=' . $ebook_id . '&request_sent=1');
    exit;
}

// Handle PDF download (if needed)
if (isset($_GET['download'])) {
    // Check access permission
    $stmt = $pdo->prepare('
        SELECT e.*, er.access_expiry_date,
               DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining,
               e.access_type as ebook_access_type
        FROM ebooks e
        LEFT JOIN ebook_requests er ON e.id = er.ebook_id AND er.username = ? AND er.status = "approved"
        WHERE e.id = ? AND e.is_active = 1
    ');
    $stmt->execute([$user['username'], $ebook_id]);
    $ebook = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$ebook) {
        header('Location: student_ebooks.php');
        exit;
    }
    
    // Check if user has access
    $has_access = false;
    if ($ebook['ebook_access_type'] == 'free') {
        $has_access = true;
    } elseif ($ebook['access_expiry_date'] && ($ebook['days_remaining'] ?? 0) >= 0) {
        $has_access = true;
    }
    
    if (!$has_access) {
        header('Location: read_ebook.php?id=' . $ebook_id . '&error=no_access');
        exit;
    }
    
    if (!$ebook['allow_download']) {
        header('Location: read_ebook.php?id=' . $ebook_id . '&error=no_download');
        exit;
    }
    
    $file_path = __DIR__ . '/../uploads/ebooks/' . $ebook['file_path'];
    $file_name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $ebook['title']) . '.' . $ebook['file_format'];
    
    if (!file_exists($file_path)) {
        header('Location: read_ebook.php?id=' . $ebook_id . '&error=file_not_found');
        exit;
    }
    
    // Log download
    $downloadStmt = $pdo->prepare('
        INSERT INTO ebook_access_logs 
        (ebook_id, patron_id, access_type, access_date, ip_address, user_agent, session_id)
        VALUES (?, ?, "download", NOW(), ?, ?, ?)
    ');
    $downloadStmt->execute([
        $ebook_id,
        $patron_id ?? 0,
        $_SERVER['REMOTE_ADDR'],
        $_SERVER['HTTP_USER_AGENT'],
        session_id()
    ]);
    
    // Serve file for download
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $file_name . '"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize($file_path));
    
    // Clear output buffer and send file
    ob_clean();
    flush();
    readfile($file_path);
    exit;
}

// Check access permission
$stmt = $pdo->prepare('
    SELECT e.*, ec.name as category_name,
           er.access_expiry_date,
           DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining,
           e.access_type as ebook_access_type,
           er.id as request_id,
           er.status as request_status
    FROM ebooks e
    LEFT JOIN ebook_categories ec ON e.category_id = ec.id
    LEFT JOIN ebook_requests er ON e.id = er.ebook_id AND er.username = ? AND er.status = "approved"
    WHERE e.id = ? AND e.is_active = 1
');
$stmt->execute([$user['username'], $ebook_id]);
$ebook = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$ebook) {
    header('Location: student_ebooks.php?error=ebook_not_found');
    exit;
}

// Check if user has access
$has_access = false;
if ($ebook['ebook_access_type'] == 'free') {
    $has_access = true;
} elseif ($ebook['access_expiry_date'] && $ebook['days_remaining'] >= 0) {
    $has_access = true;
}

// Check if user has a pending request for this ebook
$pendingRequestStmt = $pdo->prepare('
    SELECT id, status FROM ebook_requests 
    WHERE ebook_id = ? AND username = ? AND status = "pending"
');
$pendingRequestStmt->execute([$ebook_id, $user['username']]);
$pendingRequest = $pendingRequestStmt->fetch(PDO::FETCH_ASSOC);

// Check if user has a rejected request
$rejectedRequestStmt = $pdo->prepare('
    SELECT id, status FROM ebook_requests 
    WHERE ebook_id = ? AND username = ? AND status = "rejected"
    ORDER BY request_date DESC LIMIT 1
');
$rejectedRequestStmt->execute([$ebook_id, $user['username']]);
$rejectedRequest = $rejectedRequestStmt->fetch(PDO::FETCH_ASSOC);

// Log access only if user has access
if ($has_access) {
    $logStmt = $pdo->prepare('
        INSERT INTO ebook_access_logs 
        (ebook_id, patron_id, access_type, access_date, ip_address, user_agent, session_id)
        VALUES (?, ?, "view", NOW(), ?, ?, ?)
    ');
    $logStmt->execute([
        $ebook_id,
        $patron_id ?? 0,
        $_SERVER['REMOTE_ADDR'],
        $_SERVER['HTTP_USER_AGENT'],
        session_id()
    ]);
    
    // Get PDF file path for embedding
    $pdf_path = '../uploads/ebooks/' . $ebook['file_path'];
    $pdf_url = htmlspecialchars($pdf_path);
    
    // Check if file exists
    if (!file_exists(__DIR__ . '/../uploads/ebooks/' . $ebook['file_path'])) {
        $file_error = true;
    }
}

include __DIR__ . '/_header.php';

// Determine file type
$is_pdf = $ebook['file_format'] === 'pdf';
$is_image = in_array($ebook['file_format'], ['jpg', 'jpeg', 'png', 'gif']);
$is_txt = $ebook['file_format'] === 'txt';
$is_doc = in_array($ebook['file_format'], ['doc', 'docx']);

// Check for messages
$message = '';
if (isset($_GET['request_sent'])) {
    $message = '<div class="alert alert-success">Access request submitted successfully! The librarian will review your request.</div>';
}
if (isset($_GET['error'])) {
    $error = $_GET['error'];
    if ($error == 'already_requested') {
        $message = '<div class="alert alert-warning">You already have a pending or approved request for this eBook.</div>';
    } elseif ($error == 'no_access') {
        $message = '<div class="alert alert-danger">You need access to download this eBook.</div>';
    } elseif ($error == 'no_download') {
        $message = '<div class="alert alert-danger">Download is not allowed for this eBook.</div>';
    } elseif ($error == 'file_not_found') {
        $message = '<div class="alert alert-danger">eBook file not found. Please contact the librarian.</div>';
    } elseif ($error == 'free_ebook') {
        $message = '<div class="alert alert-info">This is a free eBook. You can access it directly!</div>';
    } elseif ($error == 'ebook_not_found') {
        $message = '<div class="alert alert-danger">eBook not found.</div>';
    }
}
?>

<div class="page-container">
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title"><?php echo htmlspecialchars($ebook['title']); ?></h1>
                    <p class="page-subtitle">by <?php echo htmlspecialchars($ebook['author']); ?></p>
                </div>
                <div class="header-stats">
                    <div class="stat-card">
                        <div class="stat-value"><?php echo strtoupper($ebook['file_format']); ?></div>
                        <div class="stat-label">Format</div>
                    </div>
                    <?php if ($has_access && $ebook['ebook_access_type'] == 'restricted'): ?>
                        <div class="stat-card">
                            <div class="stat-value <?php echo $ebook['days_remaining'] <= 3 ? 'text-warning' : 'text-success'; ?>">
                                <?php echo $ebook['days_remaining']; ?>
                            </div>
                            <div class="stat-label">Days Left</div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php echo $message; ?>
            
            <?php if ($has_access): ?>
                <?php if ($ebook['ebook_access_type'] == 'restricted'): ?>
                    <div class="access-info">
                        <span class="status-badge <?php echo $ebook['days_remaining'] <= 0 ? 'status-expired' : ($ebook['days_remaining'] <= 3 ? 'status-due-soon' : 'status-borrowed'); ?>">
                            <?php if ($ebook['days_remaining'] <= 0): ?>
                                Expired
                            <?php elseif ($ebook['days_remaining'] <= 3): ?>
                                Expiring in <?php echo $ebook['days_remaining']; ?> days
                            <?php else: ?>
                                Active Access
                            <?php endif; ?>
                        </span>
                        <small class="text-muted">Expires on <?php echo date('M d, Y', strtotime($ebook['access_expiry_date'])); ?></small>
                    </div>
                <?php elseif ($ebook['ebook_access_type'] == 'free'): ?>
                    <div class="access-info">
                        <span class="status-badge status-returned">
                            Free Access
                        </span>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <?php if ($ebook['ebook_access_type'] == 'restricted'): ?>
                    <div class="access-info">
                        <span class="status-badge status-due-soon">
                            Restricted Access
                        </span>
                        <small class="text-muted">Access permission required</small>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Reader Controls -->
    <div class="controls-section card">
        <div class="controls-header">
            <div class="controls-left">
                <a href="student_ebooks.php" class="btn-secondary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M19 12H5M12 19l-7-7 7-7"/>
                    </svg>
                    Back to Library
                </a>
            </div>
            
            <div class="controls-center">
                <?php if ($has_access && $ebook['allow_download']): ?>
                    <a href="read_ebook.php?id=<?php echo $ebook_id; ?>&download=1" 
                       class="btn-primary" onclick="return confirm('Download this eBook?')">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                            <polyline points="7 10 12 15 17 10"/>
                            <line x1="12" y1="15" x2="12" y2="3"/>
                        </svg>
                        Download eBook
                    </a>
                <?php endif; ?>
                
                <?php if (!$has_access && $ebook['ebook_access_type'] == 'restricted'): ?>
                    <?php if ($pendingRequest): ?>
                        <button class="btn-secondary" disabled style="cursor: not-allowed;">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M12 8v4l3 3"/>
                                <circle cx="12" cy="12" r="10"/>
                            </svg>
                            Request Pending
                        </button>
                    <?php elseif ($rejectedRequest): ?>
                        <form method="POST" style="display: inline;">
                            <input type="hidden" name="ebook_id" value="<?php echo $ebook_id; ?>">
                            <button type="submit" name="request_access" class="btn-warning">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/>
                                </svg>
                                Request Again
                            </button>
                        </form>
                    <?php else: ?>
                        <form method="POST" style="display: inline;">
                            <input type="hidden" name="ebook_id" value="<?php echo $ebook_id; ?>">
                            <button type="submit" name="request_access" class="btn-warning">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/>
                                </svg>
                                Request Access
                            </button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- eBook Viewer -->
    <div class="reader-container card">
        <?php if ($has_access): ?>
            <?php if ($is_pdf): ?>
                <!-- Custom PDF Viewer with Manual Controls -->
                <div class="pdf-viewer-container" id="pdfViewerContainer">
                    <div class="pdf-controls">
                        <div class="pdf-controls-left">
                            <button class="pdf-control-btn" onclick="fitToWidth()" title="Fit to Width">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M8 3v18M16 3v18M3 8h18M3 16h18"/>
                                </svg>
                                Fit Width
                            </button>
                            <button class="pdf-control-btn" onclick="fitToHeight()" title="Fit to Height">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M3 8h18M3 16h18M8 3v18M16 3v18"/>
                                </svg>
                                Fit Height
                            </button>
                        </div>
                        
                        <div class="pdf-controls-right">
                            <button class="pdf-control-btn" onclick="toggleFullscreen()" id="fullscreenBtn" title="Fullscreen">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/>
                                </svg>
                                Fullscreen
                            </button>
                        </div>
                    </div>
                    
                    <div class="pdf-viewer-content">
                        <?php if (isset($file_error)): ?>
                            <div class="alert alert-danger">
                                <h4>File Not Found</h4>
                                <p>The PDF file could not be found at: <?php echo $pdf_path; ?></p>
                                <p>Please contact the library administrator.</p>
                            </div>
                        <?php else: ?>
                            <div class="pdf-frame-container">
                                <iframe 
                                    src="<?php echo $pdf_url; ?>#toolbar=0&navpanes=0&scrollbar=0&view=FitH" 
                                    id="pdfFrame"
                                    class="pdf-frame"
                                    frameborder="0"
                                    scrolling="no">
                                </iframe>
                                <div class="pdf-overlay" id="pdfOverlay"></div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
            <?php elseif ($is_image): ?>
                <!-- Image Viewer -->
                <div class="image-viewer">
                    <?php
                    $image_path = '../uploads/ebooks/' . $ebook['file_path'];
                    if (file_exists(__DIR__ . '/../uploads/ebooks/' . $ebook['file_path'])) {
                        echo '<img src="' . htmlspecialchars($image_path) . '" 
                               alt="' . htmlspecialchars($ebook['title']) . '" 
                               class="ebook-image">';
                    } else {
                        echo '<div class="alert alert-danger">Image file not found.</div>';
                    }
                    ?>
                </div>
                
            <?php elseif ($is_txt): ?>
                <!-- Text File Viewer -->
                <div class="text-viewer">
                    <pre><?php 
                        $file_path = __DIR__ . '/../uploads/ebooks/' . $ebook['file_path'];
                        if (file_exists($file_path)) {
                            $content = file_get_contents($file_path);
                            echo htmlspecialchars($content);
                        } else {
                            echo "File not found.";
                        }
                    ?></pre>
                </div>
                
            <?php else: ?>
                <!-- Generic File Viewer/Download -->
                <div class="generic-viewer">
                    <div class="alert alert-info">
                        <div class="alert-icon">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="16" x2="12" y2="12"/>
                                <line x1="12" y1="8" x2="12.01" y2="8"/>
                            </svg>
                        </div>
                        <div>
                            <h4><?php echo strtoupper($ebook['file_format']); ?> Format</h4>
                            <p>This eBook is in <strong><?php echo strtoupper($ebook['file_format']); ?></strong> format. 
                               <?php if ($ebook['allow_download']): ?>
                                   Please download it to view with appropriate software.
                               <?php else: ?>
                                   View-only access. Download is not permitted.
                               <?php endif; ?>
                            </p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <!-- No Access View - Show eBook Information -->
            <div class="no-access-view">
                <div class="alert alert-warning">
                    <div class="alert-icon">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/>
                        </svg>
                    </div>
                    <div>
                        <h4>Access Required</h4>
                        <p>You need to request access to view this eBook.</p>
                        
                        <?php if ($pendingRequest): ?>
                            <div class="mt-3">
                                <p><strong>Status:</strong> Your request is pending approval.</p>
                                <small>You will be notified when the librarian reviews your request.</small>
                            </div>
                        <?php elseif ($rejectedRequest): ?>
                            <div class="mt-3">
                                <p><strong>Status:</strong> Your previous request was rejected.</p>
                                <small>You can request access again if needed.</small>
                            </div>
                        <?php else: ?>
                            <div class="mt-3">
                                <p>This is a restricted eBook. You can request access by clicking the "Request Access" button above.</p>
                                <small>Access duration: <?php echo $ebook['access_duration_days']; ?> days upon approval</small>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
    
    <!-- eBook Details -->
    <div class="details-section">
        <div class="details-grid">
            <div class="details-card card">
                <div class="details-header">
                    <h3>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                        </svg>
                        eBook Information
                    </h3>
                </div>
                <div class="details-content">
                    <div class="info-grid">
                        <div class="info-item">
                            <span class="info-label">Title:</span>
                            <span class="info-value"><?php echo htmlspecialchars($ebook['title']); ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-label">Author:</span>
                            <span class="info-value"><?php echo htmlspecialchars($ebook['author']); ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-label">Format:</span>
                            <span class="info-value"><?php echo strtoupper($ebook['file_format']); ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-label">File Size:</span>
                            <span class="info-value">
                                <?php echo formatFileSize($ebook['file_size']); ?>
                            </span>
                        </div>
                        <div class="info-item">
                            <span class="info-label">Category:</span>
                            <span class="info-value"><?php echo htmlspecialchars($ebook['category_name'] ?? 'Uncategorized'); ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-label">Year:</span>
                            <span class="info-value"><?php echo $ebook['year_published']; ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-label">Access Type:</span>
                            <span class="info-value"><?php echo ucfirst($ebook['ebook_access_type']); ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-label">ISBN:</span>
                            <span class="info-value"><?php echo htmlspecialchars($ebook['isbn'] ?? 'N/A'); ?></span>
                        </div>
                        <?php if ($ebook['ebook_access_type'] == 'restricted'): ?>
                            <div class="info-item">
                                <span class="info-label">Access Duration:</span>
                                <span class="info-value"><?php echo $ebook['access_duration_days']; ?> days</span>
                            </div>
                        <?php endif; ?>
                        <div class="info-item">
                            <span class="info-label">Downloads Allowed:</span>
                            <span class="info-value"><?php echo $ebook['allow_download'] ? 'Yes' : 'No'; ?></span>
                        </div>
                        <?php if ($has_access && $ebook['ebook_access_type'] == 'restricted'): ?>
                            <div class="info-item">
                                <span class="info-label">Days Remaining:</span>
                                <span class="info-value <?php echo $ebook['days_remaining'] <= 0 ? 'text-danger' : ($ebook['days_remaining'] <= 3 ? 'text-warning' : 'text-success'); ?>">
                                    <?php echo $ebook['days_remaining']; ?> days
                                </span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Access Expires:</span>
                                <span class="info-value"><?php echo date('M d, Y', strtotime($ebook['access_expiry_date'])); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <?php if ($ebook['description']): ?>
                        <div class="description-section">
                            <h4>Description</h4>
                            <div class="description-box">
                                <?php echo nl2br(htmlspecialchars($ebook['description'])); ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!$has_access && $ebook['ebook_access_type'] == 'restricted' && !$pendingRequest): ?>
                        <div class="access-instructions">
                            <h4>How to Get Access</h4>
                            <ol class="instructions-list">
                                <li>Click the "Request Access" button above</li>
                                <li>Wait for librarian approval (usually within 24-48 hours)</li>
                                <li>You will receive notification when access is granted</li>
                                <li>Access is valid for <?php echo $ebook['access_duration_days']; ?> days</li>
                                <li>You can request an extension 7 days before expiry</li>
                            </ol>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- Related eBooks -->
            <div class="related-card card">
                <div class="details-header">
                    <h3>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
                        </svg>
                        Related eBooks
                    </h3>
                </div>
                <div class="related-content">
                    <?php
                    $relatedStmt = $pdo->prepare('
                        SELECT e.*, ec.name as category_name FROM ebooks e
                        LEFT JOIN ebook_categories ec ON e.category_id = ec.id
                        WHERE e.is_active = 1 
                        AND e.category_id = ?
                        AND e.id != ?
                        LIMIT 4
                    ');
                    $relatedStmt->execute([$ebook['category_id'], $ebook_id]);
                    $related = $relatedStmt->fetchAll(PDO::FETCH_ASSOC);
                    
                    if (count($related) > 0):
                        foreach ($related as $rel): 
                            // Check if user has access to related eBook
                            $relatedAccessStmt = $pdo->prepare('
                                SELECT 1 FROM ebook_requests 
                                WHERE ebook_id = ? AND username = ? AND status = "approved" 
                                AND access_expiry_date >= CURDATE()
                            ');
                            $relatedAccessStmt->execute([$rel['id'], $user['username']]);
                            $hasRelatedAccess = $relatedAccessStmt->fetch() || $rel['access_type'] == 'free';
                        ?>
                            <a href="read_ebook.php?id=<?php echo $rel['id']; ?>" class="related-item">
                                <div class="related-cover">
                                    <?php if ($rel['cover_image']): ?>
                                        <img src="../uploads/ebook_covers/<?php echo htmlspecialchars($rel['cover_image']); ?>" 
                                             alt="<?php echo htmlspecialchars($rel['title']); ?>"
                                             onerror="this.src='../assets/default-book-cover.png'">
                                    <?php else: ?>
                                        <div class="related-placeholder">
                                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                                            </svg>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="related-info">
                                    <h4><?php echo htmlspecialchars($rel['title']); ?></h4>
                                    <p><?php echo htmlspecialchars($rel['author']); ?></p>
                                    <div class="related-meta">
                                        <span class="meta-category"><?php echo htmlspecialchars($rel['category_name']); ?></span>
                                        <span class="meta-access <?php echo $rel['access_type'] == 'free' ? 'text-success' : 'text-warning'; ?>">
                                            <?php echo $rel['access_type'] == 'free' ? 'Free' : 'Restricted'; ?>
                                        </span>
                                    </div>
                                </div>
                            </a>
                        <?php endforeach;
                    else: ?>
                        <div class="empty-related">
                            <p>No related eBooks found in this category.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' bytes';
    }
}
?>

<style>
:root {
    --primary: #4f46e5;
    --primary-dark: #4338ca;
    --primary-light: #eef2ff;
    --secondary: #10b981;
    --secondary-dark: #059669;
    --danger: #ef4444;
    --warning: #f59e0b;
    --success: #10b981;
    --info: #3b82f6;
    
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
    
    --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
    --shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
    --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -2px rgba(0, 0, 0, 0.1);
    --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.1);
    --shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
    
    --radius-sm: 0.375rem;
    --radius: 0.5rem;
    --radius-md: 0.75rem;
    --radius-lg: 1rem;
    --radius-xl: 1.5rem;
    
    --transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}

/* Base Styles */
.page-container {
    max-width: 1400px;
    margin: 0 auto;
    padding: 20px;
}

.page-header {
    margin-bottom: 30px;
}

.header-content {
    margin-bottom: 20px;
}

.header-title-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 20px;
    margin-bottom: 16px;
}

.page-title {
    font-size: 2rem;
    font-weight: 700;
    color: var(--gray-900);
    margin-bottom: 4px;
    line-height: 1.2;
}

.page-subtitle {
    font-size: 1.125rem;
    color: var(--gray-600);
    margin-bottom: 12px;
}

.header-stats {
    display: flex;
    gap: 16px;
}

.stat-card {
    background: white;
    border-radius: var(--radius-md);
    padding: 16px;
    min-width: 100px;
    text-align: center;
    box-shadow: var(--shadow-md);
    border: 1px solid var(--gray-200);
}

.stat-value {
    font-size: 1.5rem;
    font-weight: 700;
    color: var(--primary);
    line-height: 1;
}

.stat-label {
    font-size: 0.75rem;
    color: var(--gray-600);
    margin-top: 4px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

/* Card Styles */
.card {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    margin-bottom: 24px;
    overflow: hidden;
}

/* Controls Section */
.controls-section {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    margin-bottom: 24px;
    overflow: hidden;
}

.controls-header {
    padding: 20px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
}

.controls-left,
.controls-center {
    display: flex;
    align-items: center;
    gap: 12px;
}

/* Reader Container */
.reader-container {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    margin-bottom: 24px;
    min-height: 600px;
    overflow: hidden;
}

/* Custom PDF Viewer */
.pdf-viewer-container {
    width: 100%;
    height: 600px;
    display: flex;
    flex-direction: column;
}

.pdf-controls {
    background: var(--gray-800);
    color: white;
    padding: 10px 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    border-bottom: 1px solid var(--gray-700);
}

.pdf-controls-left,
.pdf-controls-right {
    display: flex;
    align-items: center;
    gap: 10px;
}

.pdf-control-btn {
    background: var(--gray-700);
    color: white;
    border: none;
    border-radius: var(--radius-sm);
    padding: 6px 12px;
    font-size: 0.875rem;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 6px;
    transition: var(--transition);
}

.pdf-control-btn:hover {
    background: var(--gray-600);
    transform: translateY(-1px);
}

.pdf-control-btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
    transform: none !important;
}

.page-info {
    color: white;
    font-size: 0.875rem;
    display: flex;
    align-items: center;
    gap: 8px;
}

#pageInput {
    width: 50px;
    padding: 4px 8px;
    border-radius: var(--radius-sm);
    border: 1px solid var(--gray-600);
    background: var(--gray-700);
    color: white;
    text-align: center;
    font-size: 0.875rem;
}

#pageInput:focus {
    outline: none;
    border-color: var(--primary);
}

.pdf-viewer-content {
    flex: 1;
    position: relative;
    overflow: hidden;
}

.pdf-frame-container {
    width: 100%;
    height: 100%;
    position: relative;
}

.pdf-frame {
    width: 100%;
    height: 100%;
    border: none;
}

.pdf-overlay {
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    pointer-events: none;
    z-index: 10;
}

/* Fullscreen Mode */
.pdf-viewer-container.fullscreen {
    position: fixed;
    top: 0;
    left: 0;
    width: 100vw;
    height: 100vh;
    z-index: 9999;
    background: white;
}

.pdf-viewer-container.fullscreen .pdf-viewer-content {
    height: calc(100vh - 50px);
}

.pdf-viewer-container.fullscreen .pdf-controls {
    padding: 12px 20px;
    height: 50px;
    box-sizing: border-box;
}

/* Image Viewer */
.image-viewer {
    text-align: center;
    padding: 40px;
}

.ebook-image {
    max-width: 100%;
    max-height: 500px;
    border-radius: var(--radius);
    box-shadow: var(--shadow-lg);
}

/* Text Viewer */
.text-viewer {
    background: var(--gray-50);
    border-radius: var(--radius);
    padding: 30px;
    max-height: 500px;
    overflow-y: auto;
    font-family: 'Georgia', serif;
    font-size: 16px;
    line-height: 1.6;
    color: var(--gray-800);
}

.text-viewer pre {
    margin: 0;
    white-space: pre-wrap;
    word-wrap: break-word;
    font-family: inherit;
}

/* Generic Viewer */
.generic-viewer {
    padding: 40px;
    text-align: center;
}

/* No Access View */
.no-access-view {
    padding: 40px;
}

/* Details Section */
.details-section {
    margin-top: 30px;
}

.details-grid {
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: 24px;
}

.details-card,
.related-card {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    overflow: hidden;
}

.details-header {
    padding: 20px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
}

.details-header h3 {
    margin: 0;
    font-size: 1.25rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 10px;
}

.details-content {
    padding: 24px;
}

.info-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 16px;
    margin-bottom: 24px;
}

.info-item {
    display: flex;
    justify-content: space-between;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--gray-200);
    align-items: flex-start;
}

.info-label {
    font-weight: 500;
    color: var(--gray-700);
    font-size: 0.9rem;
    flex: 1;
}

.info-value {
    color: var(--gray-800);
    font-size: 0.9rem;
    flex: 1;
    text-align: right;
    font-weight: 500;
}

.description-section {
    margin-top: 24px;
    padding-top: 24px;
    border-top: 1px solid var(--gray-200);
}

.description-section h4 {
    margin: 0 0 12px 0;
    color: var(--gray-800);
    font-size: 1.125rem;
}

.description-box {
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 16px;
    font-size: 0.95rem;
    line-height: 1.6;
    color: var(--gray-700);
}

.access-instructions {
    margin-top: 24px;
    padding-top: 24px;
    border-top: 1px solid var(--gray-200);
}

.access-instructions h4 {
    margin: 0 0 16px 0;
    color: var(--gray-800);
    font-size: 1.125rem;
}

.instructions-list {
    margin: 0;
    padding-left: 20px;
    color: var(--gray-700);
    font-size: 0.9rem;
    line-height: 1.6;
}

.instructions-list li {
    margin-bottom: 8px;
}

/* Related eBooks */
.related-content {
    padding: 20px;
}

.related-item {
    display: flex;
    gap: 16px;
    padding: 16px;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    margin-bottom: 12px;
    text-decoration: none;
    color: inherit;
    transition: var(--transition);
}

.related-item:hover {
    background: var(--gray-50);
    border-color: var(--primary);
    transform: translateX(2px);
}

.related-cover {
    width: 60px;
    height: 80px;
    flex-shrink: 0;
    border-radius: var(--radius-sm);
    overflow: hidden;
    background: var(--gray-100);
}

.related-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.related-placeholder {
    width: 100%;
    height: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--gray-400);
}

.related-info {
    flex: 1;
    min-width: 0;
}

.related-info h4 {
    margin: 0 0 4px 0;
    font-size: 0.95rem;
    color: var(--gray-900);
    line-height: 1.3;
}

.related-info p {
    margin: 0 0 8px 0;
    font-size: 0.8rem;
    color: var(--gray-600);
}

.related-meta {
    display: flex;
    gap: 8px;
    align-items: center;
}

.meta-category {
    font-size: 0.75rem;
    color: var(--gray-500);
    background: var(--gray-100);
    padding: 2px 8px;
    border-radius: 12px;
}

.meta-access {
    font-size: 0.75rem;
    font-weight: 600;
}

.empty-related {
    text-align: center;
    padding: 40px 20px;
    color: var(--gray-500);
    font-style: italic;
}

/* Button Styles */
.btn-secondary {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: var(--gray-200);
    color: var(--gray-700);
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-secondary:hover {
    background: var(--gray-300);
    transform: translateY(-1px);
}

.btn-primary {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-primary:hover {
    background: var(--primary-dark);
    transform: translateY(-1px);
}

.btn-warning {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: var(--warning);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-warning:hover {
    background: #e0780a;
    transform: translateY(-1px);
}

.btn-danger {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: var(--danger);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-danger:hover {
    background: #dc2626;
    transform: translateY(-1px);
}

.btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
    transform: none !important;
}

/* Status Badges */
.status-badge {
    display: inline-block;
    padding: 4px 12px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.status-borrowed {
    background: #dbeafe;
    color: #1e40af;
}

.status-overdue {
    background: #fee2e2;
    color: #991b1b;
}

.status-due-soon {
    background: #fef3c7;
    color: #92400e;
}

.status-returned {
    background: #d1fae5;
    color: #065f46;
}

.status-pending {
    background: #fef3c7;
    color: #92400e;
}

.status-expired {
    background: #f3f4f6;
    color: #6b7280;
}

/* Alert Styles */
.alert {
    padding: 16px;
    border-radius: var(--radius);
    margin-bottom: 16px;
    border: 1px solid transparent;
    display: flex;
    align-items: flex-start;
    gap: 12px;
}

.alert-success {
    background-color: #d1fae5;
    border-color: #a7f3d0;
    color: #065f46;
}

.alert-warning {
    background-color: #fef3c7;
    border-color: #fde68a;
    color: #92400e;
}

.alert-danger {
    background-color: #fee2e2;
    border-color: #fecaca;
    color: #991b1b;
}

.alert-info {
    background-color: #e0f2fe;
    border-color: #bae6fd;
    color: #0c4a6e;
}

.alert-icon {
    flex-shrink: 0;
    margin-top: 2px;
}

.alert h4 {
    margin: 0 0 8px 0;
    font-size: 1rem;
    font-weight: 600;
}

.alert p {
    margin: 0;
    font-size: 0.9rem;
}

/* Access Info */
.access-info {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-top: 12px;
}

/* Text Colors */
.text-danger { color: var(--danger); }
.text-warning { color: var(--warning); }
.text-success { color: var(--success); }
.text-muted { color: var(--gray-500); }

/* Utility Classes */
.mt-2 { margin-top: 8px; }
.mt-3 { margin-top: 12px; }

/* Responsive Design */
@media (max-width: 1024px) {
    .details-grid {
        grid-template-columns: 1fr;
    }
    
    .header-title-row {
        flex-direction: column;
        align-items: stretch;
        gap: 16px;
    }
    
    .header-stats {
        justify-content: center;
    }
    
    .stat-card {
        min-width: 90px;
    }
}

@media (max-width: 768px) {
    .page-container {
        padding: 16px;
    }
    
    .page-title {
        font-size: 1.5rem;
    }
    
    .page-subtitle {
        font-size: 1rem;
    }
    
    .controls-header {
        flex-direction: column;
        gap: 16px;
        padding: 16px;
    }
    
    .controls-left,
    .controls-center {
        width: 100%;
        justify-content: center;
    }
    
    .controls-center {
        order: 3;
    }
    
    .reader-container {
        min-height: 400px;
    }
    
    .pdf-viewer-container {
        height: 400px;
    }
    
    .pdf-controls {
        flex-direction: column;
        height: auto;
        gap: 10px;
        padding: 10px;
    }
    
    .pdf-controls-left,
    .pdf-controls-right {
        width: 100%;
        justify-content: center;
    }
    
    .info-grid {
        grid-template-columns: 1fr;
    }
    
    .info-item {
        flex-direction: column;
        gap: 4px;
    }
    
    .info-label,
    .info-value {
        text-align: left;
        width: 100%;
    }
    
    .btn-secondary,
    .btn-primary,
    .btn-warning {
        width: 100%;
        justify-content: center;
    }
}

@media (max-width: 480px) {
    .stat-card {
        min-width: 70px;
        padding: 12px;
    }
    
    .stat-value {
        font-size: 1.25rem;
    }
    
    .stat-label {
        font-size: 0.7rem;
    }
    
    .related-item {
        flex-direction: column;
        text-align: center;
    }
    
    .related-cover {
        width: 100%;
        height: 120px;
        margin-bottom: 12px;
    }
    
    .related-meta {
        justify-content: center;
    }
}
</style>

<script>
// PDF Viewer Variables
let isFullscreen = false;

// Initialize PDF viewer
function initPDFViewer() {
    // Set up keyboard shortcuts
    setupKeyboardShortcuts();
    
    // Try to get page count from iframe
    setTimeout(() => {
        try {
            const iframe = document.getElementById('pdfFrame');
            if (iframe && iframe.contentWindow) {
                console.log('PDF loaded');
            }
        } catch (e) {
            console.log('Cannot access iframe content');
        }
    }, 1000);
}

// View modes
function fitToWidth() {
    const iframe = document.getElementById('pdfFrame');
    if (iframe) {
        const currentSrc = iframe.src;
        const baseUrl = currentSrc.split('#')[0];
        let params = [];
        
        const hashIndex = currentSrc.indexOf('#');
        if (hashIndex !== -1) {
            const hash = currentSrc.substring(hashIndex + 1);
            params = hash.split('&');
            params = params.filter(p => !p.startsWith('view='));
        }
        
        params.push('view=FitH');
        iframe.src = baseUrl + '#' + params.join('&');
    }
}

function fitToHeight() {
    const iframe = document.getElementById('pdfFrame');
    if (iframe) {
        const currentSrc = iframe.src;
        const baseUrl = currentSrc.split('#')[0];
        let params = [];
        
        const hashIndex = currentSrc.indexOf('#');
        if (hashIndex !== -1) {
            const hash = currentSrc.substring(hashIndex + 1);
            params = hash.split('&');
            params = params.filter(p => !p.startsWith('view='));
        }
        
        params.push('view=FitV');
        iframe.src = baseUrl + '#' + params.join('&');
    }
}

// Fullscreen
function toggleFullscreen() {
    const viewer = document.getElementById('pdfViewerContainer');
    const fullscreenBtn = document.getElementById('fullscreenBtn');
    
    if (!isFullscreen) {
        // Enter fullscreen
        viewer.classList.add('fullscreen');
        document.body.style.overflow = 'hidden';
        fullscreenBtn.innerHTML = `
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M8 3v3a2 2 0 0 1-2 2H3m18 0h-3a2 2 0 0 1-2-2V3m0 18v-3a2 2 0 0 1 2-2h3M3 16h3a2 2 0 0 1 2 2v3"/>
            </svg>
            Exit Fullscreen
        `;
        fullscreenBtn.title = 'Exit Fullscreen';
        isFullscreen = true;
    } else {
        // Exit fullscreen
        viewer.classList.remove('fullscreen');
        document.body.style.overflow = '';
        fullscreenBtn.innerHTML = `
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/>
            </svg>
            Fullscreen
        `;
        fullscreenBtn.title = 'Fullscreen';
        isFullscreen = false;
    }
}

// Keyboard shortcuts
function setupKeyboardShortcuts() {
    document.addEventListener('keydown', function(e) {
        // Don't interfere with input fields
        if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') {
            return;
        }
        
        switch(e.key) {
            case 'Escape':
                if (isFullscreen) {
                    toggleFullscreen();
                }
                break;
                
            case 'f':
            case 'F':
                if (e.ctrlKey || e.metaKey) {
                    e.preventDefault();
                    toggleFullscreen();
                }
                break;
        }
    });
}

// Handle errors from URL
const urlParams = new URLSearchParams(window.location.search);
const error = urlParams.get('error');
if (error === 'file_not_found') {
    alert('eBook file not found. Please contact the librarian.');
}
if (error === 'no_download') {
    alert('Download is not allowed for this eBook.');
}

// Auto-expire warning
<?php if ($has_access && $ebook['ebook_access_type'] == 'restricted' && $ebook['days_remaining'] <= 3): ?>
setTimeout(function() {
    if (confirm('Your access to this eBook expires in <?php echo $ebook['days_remaining']; ?> days. Would you like to request an extension?')) {
        window.location.href = 'student_ebooks.php?tab=my-access';
    }
}, 30000); // Show after 30 seconds
<?php endif; ?>

// Handle form submission for request access
document.addEventListener('DOMContentLoaded', function() {
    const requestForms = document.querySelectorAll('form[method="POST"]');
    requestForms.forEach(form => {
        form.addEventListener('submit', function(e) {
            const submitBtn = this.querySelector('button[type="submit"]');
            if (submitBtn && submitBtn.name === 'request_access') {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span class="spinner">⏳</span> Processing...';
                
                if (!confirm('Are you sure you want to request access to this eBook?')) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/></svg> Request Access';
                    e.preventDefault();
                    return false;
                }
            }
        });
    });
    
    // Initialize PDF viewer if it's a PDF
    <?php if ($has_access && $is_pdf && !isset($file_error)): ?>
    initPDFViewer();
    <?php endif; ?>
});

// Add spinner animation
const style = document.createElement('style');
style.textContent = `
    .spinner {
        display: inline-block;
        animation: spin 1s linear infinite;
    }
    
    @keyframes spin {
        0% { transform: rotate(0deg); }
        100% { transform: rotate(360deg); }
    }
`;
document.head.appendChild(style);
</script>

<?php include __DIR__ . '/_footer.php'; ?>