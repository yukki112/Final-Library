<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
start_app_session();
$user = current_user();

// Initialize last activity time
if (!isset($_SESSION['LAST_ACTIVITY'])) {
    $_SESSION['LAST_ACTIVITY'] = time();
}

// Database connection for fetching notification counts
require_once __DIR__ . '/../includes/db.php';

// Function to get notification counts for different modules
function getNotificationCounts($role, $pdo) {
    $counts = [
        'view_requested_books' => 0,
        'issued_books' => 0,
        'lost_damaged_report' => 0,
        'clearance' => 0,
        'ebook_requests' => 0,
        'send_message' => 0
    ];
    
    if (!$pdo) return $counts;
    
    try {
        // For admin/librarian/assistant: count pending reservations
        if (in_array($role, ['admin', 'librarian', 'assistant'])) {
            // Count pending reservations for "View Requested Books"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM reservations WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['view_requested_books'] = $result ? (int)$result['count'] : 0;
            
            // Count pending extension requests for "Borrowed Books"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM extension_requests WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['issued_books'] = $result ? (int)$result['count'] : 0;
            
            // Count pending damage/lost reports for "Lost/Damaged Report"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM lost_damaged_reports WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['lost_damaged_report'] = $result ? (int)$result['count'] : 0;
            
            // Count pending clearances for "Clearance"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM clearances WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['clearance'] = $result ? (int)$result['count'] : 0;
            
            // Count pending ebook requests for "E-Book Requests"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM ebook_requests WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['ebook_requests'] = $result ? (int)$result['count'] : 0;
            
            // Count unread messages sent to admin/librarian for "Send Message To User"
            if ($user_id = $_SESSION['user_id'] ?? null) {
                $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM messages WHERE receiver_id = ? AND (SELECT created_at FROM messages WHERE receiver_id = ? ORDER BY created_at DESC LIMIT 1) > COALESCE((SELECT last_read FROM user_message_reads WHERE user_id = ?), '1970-01-01')");
                $stmt->execute([$user_id, $user_id, $user_id]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                $counts['send_message'] = $result ? (int)$result['count'] : 0;
            }
        }
        
        // For students/non_staff: count unread messages from admin
        if (in_array($role, ['student', 'non_staff'])) {
            if ($user_id = $_SESSION['user_id'] ?? null) {
                $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM messages WHERE receiver_id = ? AND (SELECT created_at FROM messages WHERE receiver_id = ? ORDER BY created_at DESC LIMIT 1) > COALESCE((SELECT last_read FROM user_message_reads WHERE user_id = ?), '1970-01-01')");
                $stmt->execute([$user_id, $user_id, $user_id]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                $counts['send_message_admin'] = $result ? (int)$result['count'] : 0;
            }
        }
        
    } catch (Exception $e) {
        // Silently fail - counts will remain 0
        error_log("Error fetching notification counts: " . $e->getMessage());
    }
    
    return $counts;
}

// Get notification counts
$notificationCounts = getNotificationCounts($user['role'], $pdo ?? null);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="stylesheet" href="styles/main.css" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" />
    <style>
        /* Styles for notification badges in sidebar */
        .menu-item {
            position: relative;
        }
        
        .notification-badge {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: #ef4444;
            color: white;
            font-size: 11px;
            font-weight: bold;
            min-width: 18px;
            height: 18px;
            border-radius: 9px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 4px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.2);
        }
        
        .sidebar-menu li.active .notification-badge {
            background: white;
            color: #4f46e5;
        }
        
        .menu-item.active {
            background: #4f46e5;
            color: white;
            border-radius: 8px;
            position: relative;
            overflow: hidden;
        }
        
        .menu-item.active::before {
            content: '';
            position: absolute;
            left: 0;
            top: 50%;
            transform: translateY(-50%);
            width: 4px;
            height: 70%;
            background: white;
            border-radius: 0 2px 2px 0;
        }
        
        .menu-item.active i,
        .menu-item.active span,
        .menu-item.active .notification-badge {
            color: white;
        }
        
        .menu-item.active:hover {
            background: #4338ca;
        }
        
        /* Ensure active state is visible */
        .sidebar-menu li.active {
            background: transparent;
        }

        /* Session timeout warning modal */
        .session-timeout-modal {
            display: none;
            position: fixed;
            z-index: 9999;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.5);
            backdrop-filter: blur(3px);
        }
        
        .session-modal-content {
            background-color: #fff;
            margin: 15% auto;
            padding: 25px;
            border-radius: 12px;
            width: 350px;
            max-width: 90%;
            box-shadow: 0 10px 40px rgba(0,0,0,0.2);
            text-align: center;
            animation: slideDown 0.3s ease-out;
        }
        
        @keyframes slideDown {
            from {
                transform: translateY(-50px);
                opacity: 0;
            }
            to {
                transform: translateY(0);
                opacity: 1;
            }
        }
        
        .session-modal-content h3 {
            margin: 0 0 15px 0;
            color: #1e293b;
            font-size: 20px;
        }
        
        .session-modal-content p {
            margin: 0 0 20px 0;
            color: #64748b;
            font-size: 14px;
        }
        
        .session-timer {
            font-size: 42px;
            font-weight: bold;
            color: #4f46e5;
            margin: 20px 0;
            font-family: monospace;
        }
        
        .session-warning-icon {
            font-size: 48px;
            color: #f59e0b;
            margin-bottom: 15px;
        }
        
        .session-modal-buttons {
            display: flex;
            gap: 10px;
            justify-content: center;
        }
        
        .btn-extend {
            background: #4f46e5;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            transition: background 0.2s;
        }
        
        .btn-extend:hover {
            background: #4338ca;
        }
        
        .btn-logout-now {
            background: #ef4444;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            transition: background 0.2s;
        }
        
        .btn-logout-now:hover {
            background: #dc2626;
        }
        
        /* Session timeout indicator in header */
        .session-indicator {
            margin-right: 16px;
            font-size: 13px;
            color: #64748b;
            background: #f1f5f9;
            padding: 6px 12px;
            border-radius: 20px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        
        .session-indicator i {
            color: #4f46e5;
            font-size: 14px;
        }
        
        .session-timer-small {
            font-weight: 600;
            color: #1e293b;
            min-width: 40px;
            text-align: center;
        }
    </style>
</head>
<body>
    <!-- Session Timeout Warning Modal -->
    <div id="sessionTimeoutModal" class="session-timeout-modal">
        <div class="session-modal-content">
            <div class="session-warning-icon">
                <i class="fa fa-clock"></i>
            </div>
            <h3>Session Timeout Warning</h3>
            <p>Your session will expire in</p>
            <div id="sessionTimer" class="session-timer">02:00</div>
            <p>Do you want to continue your session?</p>
            <div class="session-modal-buttons">
                <button id="extendSessionBtn" class="btn-extend">
                    <i class="fa fa-hourglass-start"></i> Continue Session
                </button>
                <button id="logoutNowBtn" class="btn-logout-now">
                    <i class="fa fa-sign-out-alt"></i> Logout Now
                </button>
            </div>
        </div>
    </div>

    <div class="app-container">
        <aside class="sidebar">
            <div class="sidebar-header">
                <div style="display:flex;align-items:center;gap:10px;">
                    <!-- Dashboard logo using the custom icon. The container has no gradient and simply shows the logo file -->
                    <div style="width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;overflow:hidden;">
                        <img src="<?= htmlspecialchars(APP_LOGO_URL) ?>" alt="Logo" style="width:100%;height:100%;object-fit:contain;" onerror="this.style.display='none'" />
                    </div>
                    <div>
                        <div style="font-weight:800;color:#1e293b;line-height:1;">LMS</div>
                        <div style="color:#6b7280;font-size:12px;">Library Management</div>
                    </div>
                </div>
            </div>
            <?php if ($user): ?>
            <ul class="sidebar-menu">
                <?php
                $role = $user['role'];
               $items = [
        ['Dashboard', 'dashboard.php', 'fa-gauge', ['admin', 'librarian', 'assistant', 'student', 'non_staff', 'teacher']],
        ['Manage Books', 'manage_books.php', 'fa-book', ['admin', 'librarian', 'assistant']],
        ['E‑Books', 'ebooks.php', 'fa-book-open-reader', ['admin', 'librarian', 'assistant']],
        ['Library Resources', 'manage_items.php', 'fa-solid fa-boxes-stacked', ['admin', 'librarian', 'assistant']],
        ['Storage & Stockroom', 'storage.php', 'fa-warehouse', ['admin', 'librarian', 'assistant']],
        ['Library Map', 'library_map.php', 'fa-map', ['admin', 'librarian', 'assistant']],
        ['Books', 'books.php', 'fa-book', ['student', 'non_staff', 'teacher']],
        ['Request Book', 'request_book.php', 'fa-book-medical', ['student', 'non_staff', 'teacher']],
        ['My Borrowed Books', 'my_borrowed_books.php', 'fa-user-clock', ['student', 'non_staff', 'teacher']],
        ['Book Requests', 'view_requested_books.php', 'fa-eye', ['admin', 'librarian', 'assistant']],
        ['Borrowed Books', 'issued_books.php', 'fa-file-lines', ['admin', 'librarian', 'assistant']],
        ['Lost/Damaged Report', 'lost_damaged_report.php', 'fa-triangle-exclamation', ['admin', 'librarian', 'assistant']],
        ['Library Monitoring', 'student_information.php', 'fa-user-graduate', ['admin', 'librarian', 'assistant']],
        ['Lost/Damaged Report', 'student_report.php', 'fa-triangle-exclamation', ['student', 'non_staff', 'teacher']],
        ['E-Books', 'student_ebooks.php', 'fa-book-open-reader', ['student', 'non_staff', 'teacher']],
        ['Request Clearance', 'request_clearance.php', 'fa-circle-check', ['student', 'non_staff', 'teacher']],
        ['Library Clearance', 'clearance.php', 'fa-circle-check', ['admin', 'librarian', 'assistant']],
        ['ChatBot', 'send_message_admin.php', 'fa-comment', ['student', 'non_staff', 'teacher']],
        ['Audit Logs', 'audit.php', 'fa-shield-halved', ['admin', 'librarian', 'assistant']],
        ['System Users', 'manage_user.php', 'fa-users', ['admin', 'librarian', 'assistant']],
        ['Profile', 'profile_details.php', 'fa-user', ['admin', 'librarian', 'assistant', 'student', 'non_staff', 'teacher']],
    ];
                
                // Determine the current request URI (including query) for accurate active highlighting.
                $curr = $_SERVER['REQUEST_URI'] ?? '';
                // Extract just the filename for comparison
                $current_file = basename(parse_url($curr, PHP_URL_PATH) ?? '');
                
                foreach ($items as [$label,$href,$icon,$roles]) {
                    if (!in_array($role, $roles, true)) continue;
                    
                    // Get the filename from href
                    $href_file = basename($href);
                    
                    // Mark active if current file matches href file
                    $active = ($current_file === $href_file) ? 'active' : '';
                    
                    // Get notification count for this module
                    $badge_count = 0;
                    $badge_html = '';
                    
                    // Map href files to notification count keys
                    switch ($href_file) {
                        case 'view_requested_books.php':
                            $badge_count = $notificationCounts['view_requested_books'];
                            break;
                        case 'issued_books.php':
                            $badge_count = $notificationCounts['issued_books'];
                            break;
                        case 'lost_damaged_report.php':
                            $badge_count = $notificationCounts['lost_damaged_report'];
                            break;
                        case 'clearance.php':
                            $badge_count = $notificationCounts['clearance'];
                            break;
                        case 'ebook_requests.php':
                            $badge_count = $notificationCounts['ebook_requests'];
                            break;
                        case 'send_message.php':
                            $badge_count = $notificationCounts['send_message'];
                            break;
                        case 'send_message_admin.php':
                            $badge_count = $notificationCounts['send_message_admin'] ?? 0;
                            break;
                    }
                    
                    if ($badge_count > 0) {
                        $badge_html = '<span class="notification-badge">' . $badge_count . '</span>';
                    }
                    
                    echo '<li class="' . $active . '">';
                    echo '<a class="menu-item ' . $active . '" href="' . htmlspecialchars($href) . '">';
                    echo '<i class="fa ' . $icon . '"></i>';
                    echo '<span>' . htmlspecialchars($label) . '</span>';
                    echo $badge_html;
                    echo '</a></li>';
                }
                ?>
            </ul>
            <div class="sidebar-footer">
                <div class="user-card">
                    <div class="user-avatar"><i class="fa fa-user"></i></div>
                    <div class="user-meta">
                        <div class="user-name"><?= htmlspecialchars($user['username']) ?></div>
                        <div class="user-role"><?= htmlspecialchars($user['role']) ?></div>
                    </div>
                    <button id="logoutBtn" class="user-logout" title="Logout"><i class="fa fa-right-from-bracket"></i></button>
                </div>
            </div>
            <?php endif; ?>
        </aside>
        <main class="main-content">
            <div class="module-header">
                <div class="page-line">
                    <h1 class="page-heading">Overview</h1>
                </div>
                <div class="header-right">
                    <!-- Session timeout indicator -->
                    <div class="session-indicator">
                        <i class="fa fa-hourglass-half"></i>
                        <span>Session:</span>
                        <span id="sessionTimerSmall" class="session-timer-small">02:00</span>
                    </div>

                    <!-- Notification bell.  When clicked it links to the notifications page.  The badge
                         displays the count of unread notifications and updates periodically via JavaScript. -->
                    <div class="notification-bell" style="position:relative; margin-right:16px;">
                        <a href="notifications.php" style="color:#374151; font-size:18px; position:relative; display:inline-block;">
                            <i class="fa fa-bell"></i>
                            <span id="notifBadge" style="position:absolute; top:-6px; right:-8px; background:#ef4444; color:#fff; font-size:10px; padding:2px 4px; border-radius:9999px; display:none;">0</span>
                        </a>
                    </div>
                    <div class="current-period"><i class="fa fa-calendar"></i> <?= date('F Y') ?></div>
                </div>
            </div>
            <!-- Initialize CSRF token for API calls -->
            <script>
              (async function(){
                try {
                  const r = await fetch('../api/auth.php');
                  const d = await r.json();
                  if (d && d.csrf) sessionStorage.setItem('csrf', d.csrf);
                } catch(e) {}
              })();
            </script>
            
            <!-- Session Timeout Script (2 minutes) -->
            <script>
                // Session timeout configuration
                const SESSION_TIMEOUT = 120; // 2 minutes in seconds
                const WARNING_TIME = 20; // Show warning 20 seconds before timeout
                const HEARTBEAT_INTERVAL = 60; // Send heartbeat every 60 seconds
                
                let timeRemaining = SESSION_TIMEOUT;
                let timerInterval;
                let heartbeatInterval;
                let warningShown = false;
                let extendRequested = false;
                
                const modal = document.getElementById('sessionTimeoutModal');
                const timerDisplay = document.getElementById('sessionTimer');
                const smallTimerDisplay = document.getElementById('sessionTimerSmall');
                const extendBtn = document.getElementById('extendSessionBtn');
                const logoutNowBtn = document.getElementById('logoutNowBtn');
                
                // Update timer display
                function updateTimerDisplay() {
                    const minutes = Math.floor(timeRemaining / 60);
                    const seconds = timeRemaining % 60;
                    const timeString = `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
                    
                    if (timerDisplay) timerDisplay.textContent = timeString;
                    if (smallTimerDisplay) smallTimerDisplay.textContent = timeString;
                    
                    // Change color when warning threshold reached
                    if (timeRemaining <= WARNING_TIME) {
                        if (smallTimerDisplay) {
                            smallTimerDisplay.style.color = '#ef4444';
                            smallTimerDisplay.style.fontWeight = 'bold';
                        }
                    } else {
                        if (smallTimerDisplay) {
                            smallTimerDisplay.style.color = '#1e293b';
                            smallTimerDisplay.style.fontWeight = '600';
                        }
                    }
                }
                
                // Reset timer
                function resetTimer() {
                    timeRemaining = SESSION_TIMEOUT;
                    warningShown = false;
                    if (modal) modal.style.display = 'none';
                    updateTimerDisplay();
                }
                
                // Show warning modal
                function showWarningModal() {
                    if (!warningShown && !extendRequested && modal) {
                        modal.style.display = 'block';
                        warningShown = true;
                    }
                }
                
                // Send heartbeat to server
                async function sendHeartbeat() {
                    try {
                        const csrfToken = sessionStorage.getItem('csrf');
                        if (!csrfToken) return false;
                        
                        const response = await fetch('../api/heartbeat.php', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                            },
                            body: JSON.stringify({
                                csrf: csrfToken
                            })
                        });
                        
                        if (response.ok) {
                            const data = await response.json();
                            return data.success === true;
                        } else if (response.status === 401) {
                            // Session expired on server
                            window.location.href = 'logout.php?timeout=1';
                            return false;
                        }
                    } catch (error) {
                        console.error('Heartbeat error:', error);
                    }
                    return false;
                }
                
                // Extend session
                async function extendSession() {
                    extendRequested = true;
                    
                    const success = await sendHeartbeat();
                    
                    if (success) {
                        resetTimer();
                    } else {
                        // If heartbeat fails, try one more time then redirect to logout
                        setTimeout(async () => {
                            const retrySuccess = await sendHeartbeat();
                            if (!retrySuccess) {
                                window.location.href = 'logout.php?timeout=1';
                            } else {
                                resetTimer();
                            }
                        }, 1000);
                    }
                    
                    extendRequested = false;
                }
                
                // Handle user activity
                function handleUserActivity() {
                    if (!extendRequested) {
                        resetTimer();
                        // Send heartbeat on significant activity
                        sendHeartbeat();
                    }
                }
                
                // Start timer countdown
                function startTimer() {
                    if (timerInterval) clearInterval(timerInterval);
                    
                    timerInterval = setInterval(() => {
                        if (!extendRequested) {
                            timeRemaining--;
                            
                            if (timeRemaining <= WARNING_TIME && timeRemaining > 0) {
                                showWarningModal();
                            }
                            
                            if (timeRemaining <= 0) {
                                // Session expired - logout
                                clearInterval(timerInterval);
                                clearInterval(heartbeatInterval);
                                window.location.href = 'logout.php?timeout=1';
                            }
                            
                            updateTimerDisplay();
                        }
                    }, 1000);
                }
                
                // Start heartbeat interval
                function startHeartbeat() {
                    if (heartbeatInterval) clearInterval(heartbeatInterval);
                    
                    // Send heartbeat periodically
                    heartbeatInterval = setInterval(() => {
                        if (!extendRequested && !warningShown) {
                            sendHeartbeat();
                        }
                    }, HEARTBEAT_INTERVAL * 1000);
                }
                
                // Add event listeners for user activity
                ['click', 'mousemove', 'keypress', 'scroll', 'touchstart'].forEach(event => {
                    document.addEventListener(event, handleUserActivity);
                });
                
                // Extend button click handler
                if (extendBtn) {
                    extendBtn.addEventListener('click', () => {
                        if (modal) modal.style.display = 'none';
                        extendSession();
                    });
                }
                
                // Logout now button click handler
                if (logoutNowBtn) {
                    logoutNowBtn.addEventListener('click', () => {
                        window.location.href = 'logout.php';
                    });
                }
                
                // Logout button in sidebar
                document.getElementById('logoutBtn')?.addEventListener('click', () => {
                    window.location.href = 'logout.php';
                });
                
                // Initialize timer
                resetTimer();
                startTimer();
                startHeartbeat();
                
                // Reset timer when page becomes visible again
                document.addEventListener('visibilitychange', () => {
                    if (!document.hidden) {
                        handleUserActivity();
                    }
                });
                
                // Handle before unload to clean up
                window.addEventListener('beforeunload', () => {
                    if (timerInterval) clearInterval(timerInterval);
                    if (heartbeatInterval) clearInterval(heartbeatInterval);
                });
            </script>
            
            <!-- Poll for unread notifications every 30 seconds and update the badge. -->
            <script>
              async function refreshNotifications(){
                try {
                  const res = await fetch('../api/notifications.php?all=1');
                  const list = await res.json();
                  if (!Array.isArray(list)) return;
                  // Count unread notifications for the current user (is_read == 0)
                  const unread = list.filter(n => !n.is_read).length;
                  const badge = document.getElementById('notifBadge');
                  if (badge){
                    if (unread > 0){
                      badge.textContent = unread;
                      badge.style.display = 'inline-block';
                    } else {
                      badge.style.display = 'none';
                    }
                  }
                } catch(e){ /* ignore */ }
              }
              // Initial fetch and periodic refresh
              refreshNotifications();
              setInterval(refreshNotifications, 30000);
            </script>