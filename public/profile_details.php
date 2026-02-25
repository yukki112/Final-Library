<?php
// Enhanced Profile Details Page with modern design
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();

// Generate CSRF token
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$csrf_token = $_SESSION['csrf_token'] ?? '';
if (empty($csrf_token)) {
    $csrf_token = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $csrf_token;
}

// Fetch the current user and extended profile details
$user = current_user();
$pdo = DB::conn();
$details = [];

if ($user) {
    // Get patron details
    $stmt = $pdo->prepare("
        SELECT p.*, 
               COUNT(DISTINCT bl.id) as total_borrowed,
               COUNT(DISTINCT CASE WHEN bl.status IN ('borrowed', 'overdue') THEN bl.id END) as active_borrows,
               COUNT(DISTINCT r.id) as total_reservations,
               COUNT(DISTINCT CASE WHEN r.status = 'pending' THEN r.id END) as pending_reservations
        FROM patrons p
        LEFT JOIN borrow_logs bl ON bl.patron_id = p.id
        LEFT JOIN reservations r ON r.patron_id = p.id
        WHERE p.id = ?
        GROUP BY p.id
    ");
    $stmt->execute([$user['patron_id']]);
    $patron = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Get recent activity
    $recentActivity = $pdo->prepare("
        (SELECT 'borrow' as type, b.title, bl.borrowed_at as date, bl.status
         FROM borrow_logs bl
         JOIN books b ON bl.book_id = b.id
         WHERE bl.patron_id = ?
         ORDER BY bl.borrowed_at DESC
         LIMIT 5)
        UNION ALL
        (SELECT 'reservation' as type, b.title, r.reserved_at as date, r.status
         FROM reservations r
         JOIN books b ON r.book_id = b.id
         WHERE r.patron_id = ?
         ORDER BY r.reserved_at DESC
         LIMIT 5)
        ORDER BY date DESC
        LIMIT 10
    ");
    $recentActivity->execute([$user['patron_id'], $user['patron_id']]);
    $activities = $recentActivity->fetchAll(PDO::FETCH_ASSOC);
}

// Determine active tab
$activeTab = $activeTab ?? 'profile';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile Details - Library System</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
        }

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

        body {
            background: white;
            min-height: 100vh;
        }

        .profile-wrapper {
            max-width: 1400px;
            margin: 0 auto;
            padding: 20px;
        }

        /* Header Styles */
        .profile-header {
            background: white;
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-xl);
            padding: 32px;
            margin-bottom: 24px;
            position: relative;
            overflow: hidden;
        }

        .profile-header::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, var(--primary), var(--secondary), var(--warning), var(--danger));
        }

        .header-content {
            display: flex;
            align-items: center;
            gap: 24px;
            flex-wrap: wrap;
        }

        .avatar-wrapper {
            position: relative;
        }

        .profile-avatar {
            width: 100px;
            height: 100px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 40px;
            font-weight: 600;
            box-shadow: var(--shadow-lg);
            border: 4px solid white;
        }

        .avatar-badge {
            position: absolute;
            bottom: 0;
            right: 0;
            width: 24px;
            height: 24px;
            background: var(--success);
            border: 3px solid white;
            border-radius: 50%;
        }

        .header-info {
            flex: 1;
        }

        .header-info h1 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--gray-800);
            margin-bottom: 4px;
        }

        .header-info .role-badge {
            display: inline-flex;
            align-items: center;
            padding: 6px 16px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 30px;
            font-size: 0.875rem;
            font-weight: 500;
            text-transform: capitalize;
            box-shadow: var(--shadow-md);
        }

        .header-stats {
            display: flex;
            gap: 24px;
            margin-top: 16px;
        }

        .stat-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 8px 16px;
            background: var(--gray-50);
            border-radius: var(--radius);
            border: 1px solid var(--gray-200);
        }

        .stat-value {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--primary);
        }

        .stat-label {
            font-size: 0.875rem;
            color: var(--gray-500);
        }

        .header-actions {
            display: flex;
            gap: 12px;
            align-items: center;
            margin-left: auto;
        }

        .btn-refresh {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 10px 20px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: var(--radius);
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            transition: var(--transition);
        }

        .btn-refresh:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
        }

        /* Layout */
        .profile-layout {
            display: grid;
            grid-template-columns: 280px 1fr;
            gap: 24px;
        }

        @media (max-width: 768px) {
            .profile-layout {
                grid-template-columns: 1fr;
            }
        }

        /* Sidebar */
        .profile-sidebar {
            background: white;
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-lg);
            overflow: hidden;
            height: fit-content;
            position: sticky;
            top: 20px;
        }

        

        

        .profile-nav {
            padding: 16px;
        }

        .profile-nav-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            text-decoration: none;
            color: var(--gray-600);
            border-radius: var(--radius);
            transition: var(--transition);
            font-weight: 500;
            margin-bottom: 4px;
        }

        .profile-nav-item:hover {
            background: var(--gray-50);
            color: var(--primary);
            transform: translateX(4px);
        }

        .profile-nav-item.active {
            background: linear-gradient(135deg, #667eea20 0%, #764ba220 100%);
            color: var(--primary);
            border-left: 3px solid var(--primary);
        }

        .profile-nav-item i {
            width: 20px;
            text-align: center;
            font-style: normal;
            font-weight: 600;
        }

        /* Main Content */
        .profile-content {
            background: white;
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-lg);
            overflow: hidden;
        }

        .content-header {
            padding: 24px 32px;
            background: linear-gradient(135deg, var(--gray-50), white);
            border-bottom: 1px solid var(--gray-200);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
        }

        .content-header h2 {
            font-size: 1.5rem;
            font-weight: 600;
            color: var(--gray-800);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .content-header h2 svg {
            color: var(--primary);
        }

        .edit-btn {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 10px 24px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: var(--radius);
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            transition: var(--transition);
        }

        .edit-btn:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
        }

        .edit-btn.cancel {
            background: var(--gray-600);
        }

        .edit-btn.cancel:hover {
            background: var(--gray-700);
        }

        /* Profile Grid */
        .profile-grid {
            padding: 32px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 24px;
        }

        .profile-card {
            background: var(--gray-50);
            border: 1px solid var(--gray-200);
            border-radius: var(--radius);
            overflow: hidden;
            transition: var(--transition);
        }

        .profile-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-md);
            border-color: var(--primary-light);
        }

        .card-header {
            padding: 16px 20px;
            background: linear-gradient(135deg, white, var(--gray-50));
            border-bottom: 1px solid var(--gray-200);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .card-header h3 {
            font-size: 1rem;
            font-weight: 600;
            color: var(--gray-700);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .card-header svg {
            color: var(--primary);
        }

        .card-body {
            padding: 20px;
        }

        .profile-field {
            margin-bottom: 16px;
            padding-bottom: 16px;
            border-bottom: 1px dashed var(--gray-200);
        }

        .profile-field:last-child {
            margin-bottom: 0;
            padding-bottom: 0;
            border-bottom: none;
        }

        .field-label {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.75rem;
            color: var(--gray-500);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 4px;
        }

        .field-label svg {
            width: 14px;
            height: 14px;
        }

        .field-value {
            font-size: 1rem;
            color: var(--gray-800);
            font-weight: 500;
            word-break: break-word;
            padding-left: 20px;
        }

        .field-value.empty {
            color: var(--gray-400);
            font-style: italic;
        }

        /* Edit Form */
        .edit-form {
            padding: 32px;
            background: linear-gradient(135deg, var(--gray-50), white);
            border-top: 1px solid var(--gray-200);
            animation: slideDown 0.3s ease;
        }

        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 24px;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            font-size: 0.875rem;
            font-weight: 500;
            color: var(--gray-700);
            margin-bottom: 6px;
        }

        .form-input {
            width: 100%;
            padding: 12px 16px;
            border: 1px solid var(--gray-300);
            border-radius: var(--radius);
            font-size: 0.95rem;
            transition: var(--transition);
            background: white;
        }

        .form-input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }

        .form-input[readonly] {
            background: var(--gray-100);
            cursor: not-allowed;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            padding-top: 24px;
            border-top: 1px solid var(--gray-200);
        }

        .btn-primary {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 12px 24px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: var(--radius);
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            transition: var(--transition);
        }

        .btn-primary:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
        }

        .btn-primary:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .btn-secondary {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 12px 24px;
            background: var(--gray-200);
            color: var(--gray-700);
            border: none;
            border-radius: var(--radius);
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            transition: var(--transition);
        }

        .btn-secondary:hover {
            background: var(--gray-300);
        }

        /* Activity Feed */
        .activity-feed {
            padding: 32px;
            background: linear-gradient(135deg, var(--gray-50), white);
            border-top: 1px solid var(--gray-200);
        }

        .activity-feed h3 {
            font-size: 1.125rem;
            color: var(--gray-800);
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .activity-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .activity-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            background: white;
            border: 1px solid var(--gray-200);
            border-radius: var(--radius);
            transition: var(--transition);
        }

        .activity-item:hover {
            background: var(--gray-50);
            transform: translateX(4px);
        }

        .activity-icon {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .activity-icon.borrow {
            background: #dbeafe;
            color: #2563eb;
        }

        .activity-icon.reservation {
            background: #fef3c7;
            color: #d97706;
        }

        .activity-details {
            flex: 1;
        }

        .activity-title {
            font-weight: 500;
            color: var(--gray-800);
            margin-bottom: 2px;
        }

        .activity-meta {
            display: flex;
            gap: 12px;
            font-size: 0.75rem;
            color: var(--gray-500);
        }

        .activity-status {
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.7rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .activity-status.pending {
            background: #fef3c7;
            color: #92400e;
        }

        .activity-status.borrowed {
            background: #dbeafe;
            color: #1e40af;
        }

        .activity-status.returned {
            background: #d1fae5;
            color: #065f46;
        }

        .activity-status.overdue {
            background: #fee2e2;
            color: #991b1b;
        }

        .activity-status.approved {
            background: #d1fae5;
            color: #065f46;
        }

        .activity-status.fulfilled {
            background: #e0e7ff;
            color: #3730a3;
        }

        /* Messages */
        .message {
            padding: 16px 20px;
            border-radius: var(--radius);
            margin: 0 32px 20px 32px;
            font-size: 0.95rem;
            display: none;
            animation: slideDown 0.3s ease;
        }

        .message.success {
            background: #d1fae5;
            color: #065f46;
            border: 1px solid #a7f3d0;
        }

        .message.error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .message.info {
            background: #dbeafe;
            color: #1e40af;
            border: 1px solid #bfdbfe;
        }

        .loading {
            text-align: center;
            padding: 40px;
            color: var(--gray-500);
            display: none;
        }

        .spinner {
            width: 40px;
            height: 40px;
            border: 3px solid var(--gray-200);
            border-top: 3px solid var(--primary);
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin: 0 auto 16px;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/_header.php'; ?>

    <div class="profile-wrapper">
        <!-- Header -->
        <div class="profile-header">
            <div class="header-content">
                <div class="avatar-wrapper">
                    <div class="profile-avatar">
                        <?php echo strtoupper(substr($user['name'] ?? 'U', 0, 1)); ?>
                    </div>
                    <div class="avatar-badge"></div>
                </div>
                
                <div class="header-info">
                    <h1><?php echo htmlspecialchars($user['name'] ?? 'User'); ?></h1>
                    <span class="role-badge">
                        <?php echo htmlspecialchars($user['role'] ?? 'user'); ?>
                    </span>
                    
                    <div class="header-stats">
                        <div class="stat-item">
                            <span class="stat-value"><?php echo $patron['total_borrowed'] ?? 0; ?></span>
                            <span class="stat-label">Total Borrowed</span>
                        </div>
                        <div class="stat-item">
                            <span class="stat-value"><?php echo $patron['active_borrows'] ?? 0; ?></span>
                            <span class="stat-label">Active</span>
                        </div>
                        <div class="stat-item">
                            <span class="stat-value"><?php echo $patron['pending_reservations'] ?? 0; ?></span>
                            <span class="stat-label">Pending</span>
                        </div>
                    </div>
                </div>
                
                <div class="header-actions">
                    <button class="btn-refresh" onclick="window.location.reload()">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M23 4v6h-6"/>
                            <path d="M1 20v-6h6"/>
                            <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
                        </svg>
                        Refresh
                    </button>
                </div>
            </div>
        </div>

        <!-- Main Layout -->
        <div class="profile-layout">
            <!-- Sidebar -->
            <div class="profile-sidebar">
                <div class="sidebar-header">
                    <h3>Account Menu</h3>
                    <p>Manage your profile</p>
                </div>
                
                <div class="profile-nav">
                    <a href="profile_details.php" class="profile-nav-item <?php echo $activeTab === 'profile' ? 'active' : ''; ?>">
                        <i>👤</i>
                        <span>Profile Information</span>
                    </a>
                    <a href="change_password.php" class="profile-nav-item <?php echo $activeTab === 'password' ? 'active' : ''; ?>">
                        <i>🔒</i>
                        <span>Change Password</span>
                    </a>
                </div>
            </div>

            <!-- Main Content -->
            <div class="profile-content">
                <div class="content-header">
                    <h2>
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                            <circle cx="12" cy="7" r="4"/>
                        </svg>
                        Personal Information
                    </h2>
                    <button id="editProfileBtn" class="edit-btn">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 20h9"/>
                            <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                        </svg>
                        Edit Profile
                    </button>
                </div>

                <div class="message" id="message"></div>

                <!-- Profile Information Grid -->
                <div class="profile-grid">
                    <!-- Basic Information -->
                    <div class="profile-card">
                        <div class="card-header">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                                <circle cx="12" cy="7" r="4"/>
                            </svg>
                            <h3>Basic Information</h3>
                        </div>
                        <div class="card-body">
                            <div class="profile-field">
                                <span class="field-label">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                                        <circle cx="12" cy="7" r="4"/>
                                    </svg>
                                    Full Name
                                </span>
                                <div class="field-value"><?php echo htmlspecialchars($user['name'] ?? 'Not set'); ?></div>
                            </div>
                            <div class="profile-field">
                                <span class="field-label">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="4"/>
                                        <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                                    </svg>
                                    Email Address
                                </span>
                                <div class="field-value"><?php echo htmlspecialchars($user['email'] ?? 'Not set'); ?></div>
                            </div>
                            <div class="profile-field">
                                <span class="field-label">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.362 1.903.7 2.81a2 2 0 0 1-.45 2.11L8 10a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.338 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/>
                                    </svg>
                                    Phone Number
                                </span>
                                <div class="field-value <?php echo empty($user['phone'] ?? '') ? 'empty' : ''; ?>">
                                    <?php echo htmlspecialchars($user['phone'] ?? 'Not provided'); ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Account Details -->
                    <div class="profile-card">
                        <div class="card-header">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                                <line x1="16" y1="2" x2="16" y2="6"/>
                                <line x1="8" y1="2" x2="8" y2="6"/>
                                <line x1="3" y1="10" x2="21" y2="10"/>
                            </svg>
                            <h3>Account Details</h3>
                        </div>
                        <div class="card-body">
                            <div class="profile-field">
                                <span class="field-label">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M12 2v4"/>
                                        <path d="M12 22v-4"/>
                                        <path d="M4.93 4.93l2.83 2.83"/>
                                        <path d="M19.07 19.07l-2.83-2.83"/>
                                        <path d="M2 12h4"/>
                                        <path d="M22 12h-4"/>
                                        <path d="M4.93 19.07l2.83-2.83"/>
                                        <path d="M19.07 4.93l-2.83 2.83"/>
                                    </svg>
                                    Username
                                </span>
                                <div class="field-value"><?php echo htmlspecialchars($user['username'] ?? 'Not set'); ?></div>
                            </div>
                            <div class="profile-field">
                                <span class="field-label">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                                        <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                    </svg>
                                    Role
                                </span>
                                <div class="field-value" style="text-transform: capitalize;">
                                    <?php echo htmlspecialchars($user['role'] ?? 'user'); ?>
                                </div>
                            </div>
                            <div class="profile-field">
                                <span class="field-label">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="8" r="4"/>
                                        <path d="M5.37 20c.92-3 4.29-4 6.63-4s5.71 1 6.63 4"/>
                                    </svg>
                                    Library ID
                                </span>
                                <div class="field-value"><?php echo htmlspecialchars($patron['library_id'] ?? 'Not set'); ?></div>
                            </div>
                        </div>
                    </div>

                    <!-- Academic Information -->
                    <div class="profile-card">
                        <div class="card-header">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M12 19l7-7 3 3-7 7-3-3z"/>
                                <path d="M18 13l-1.5-7.5L2 2l3.5 14.5L13 18l5-5z"/>
                                <path d="M2 2l7.586 7.586"/>
                                <circle cx="11" cy="11" r="2"/>
                            </svg>
                            <h3>Academic Information</h3>
                        </div>
                        <div class="card-body">
                            <?php if (!empty($patron['department'])): ?>
                            <div class="profile-field">
                                <span class="field-label">Department</span>
                                <div class="field-value"><?php echo htmlspecialchars($patron['department']); ?></div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($patron['course'])): ?>
                            <div class="profile-field">
                                <span class="field-label">Course</span>
                                <div class="field-value"><?php echo htmlspecialchars($patron['course']); ?></div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($patron['year_level'])): ?>
                            <div class="profile-field">
                                <span class="field-label">Year Level</span>
                                <div class="field-value"><?php echo htmlspecialchars($patron['year_level']); ?></div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($patron['semester'])): ?>
                            <div class="profile-field">
                                <span class="field-label">Semester</span>
                                <div class="field-value"><?php echo htmlspecialchars($patron['semester']); ?></div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (empty($patron['department']) && empty($patron['course']) && empty($patron['year_level']) && empty($patron['semester'])): ?>
                            <div class="field-value empty">No academic information available</div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Address Information -->
                    <?php if (!empty($patron['address'])): ?>
                    <div class="profile-card">
                        <div class="card-header">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M20 10c0 4.418-8 12-8 12s-8-7.582-8-12a8 8 0 1 1 16 0z"/>
                                <circle cx="12" cy="10" r="3"/>
                            </svg>
                            <h3>Address</h3>
                        </div>
                        <div class="card-body">
                            <div class="field-value"><?php echo htmlspecialchars($patron['address']); ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Edit Form -->
                <form id="editProfileForm" class="edit-form" style="display: none;">
                    <h3 style="margin-bottom: 24px; color: var(--gray-800); font-size: 1.125rem;">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right: 8px;">
                            <path d="M12 20h9"/>
                            <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                        </svg>
                        Edit Profile Information
                    </h3>
                    
                    <input type="hidden" id="editUserId" value="<?php echo (int)($user['id'] ?? 0); ?>" />
                    <input type="hidden" id="editPatronId" value="<?php echo (int)($user['patron_id'] ?? 0); ?>" />
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="editName">Full Name *</label>
                            <input type="text" id="editName" class="form-input" 
                                   value="<?php echo htmlspecialchars($user['name'] ?? ''); ?>" 
                                   placeholder="Enter your full name" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="editEmail">Email Address *</label>
                            <input type="email" id="editEmail" class="form-input" 
                                   value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" 
                                   placeholder="Enter your email address" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="editPhone">Phone Number</label>
                            <input type="text" id="editPhone" class="form-input" 
                                   value="<?php echo htmlspecialchars($user['phone'] ?? ''); ?>" 
                                   placeholder="Enter your phone number">
                        </div>
                        
                        <div class="form-group">
                            <label for="editAddress">Address</label>
                            <input type="text" id="editAddress" class="form-input" 
                                   value="<?php echo htmlspecialchars($patron['address'] ?? ''); ?>" 
                                   placeholder="Enter your address">
                        </div>
                        
                        <div class="form-group">
                            <label for="editDepartment">Department</label>
                            <input type="text" id="editDepartment" class="form-input" 
                                   value="<?php echo htmlspecialchars($patron['department'] ?? ''); ?>" 
                                   placeholder="Enter your department">
                        </div>
                        
                        <div class="form-group">
                            <label for="editCourse">Course</label>
                            <input type="text" id="editCourse" class="form-input" 
                                   value="<?php echo htmlspecialchars($patron['course'] ?? ''); ?>" 
                                   placeholder="Enter your course">
                        </div>
                        
                        <div class="form-group">
                            <label for="editYearLevel">Year Level</label>
                            <input type="text" id="editYearLevel" class="form-input" 
                                   value="<?php echo htmlspecialchars($patron['year_level'] ?? ''); ?>" 
                                   placeholder="Enter your year level">
                        </div>
                        
                        <div class="form-group">
                            <label for="editSemester">Semester</label>
                            <input type="text" id="editSemester" class="form-input" 
                                   value="<?php echo htmlspecialchars($patron['semester'] ?? ''); ?>" 
                                   placeholder="Enter your semester">
                        </div>
                    </div>
                    
                    <div class="form-actions">
                        <button type="button" id="cancelEdit" class="btn-secondary">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M18 6 6 18"/>
                                <path d="m6 6 12 12"/>
                            </svg>
                            Cancel
                        </button>
                        <button type="button" id="saveEdit" class="btn-primary">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M20 6 9 17l-5-5"/>
                            </svg>
                            Save Changes
                        </button>
                    </div>
                </form>

                <!-- Loading Indicator -->
                <div class="loading" id="loading">
                    <div class="spinner"></div>
                    <p>Updating profile information...</p>
                </div>

                <!-- Recent Activity -->
                <?php if (!empty($activities)): ?>
                <div class="activity-feed">
                    <h3>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <polyline points="12 6 12 12 16 14"/>
                        </svg>
                        Recent Activity
                    </h3>
                    
                    <div class="activity-list">
                        <?php foreach ($activities as $activity): ?>
                        <div class="activity-item">
                            <div class="activity-icon <?php echo $activity['type']; ?>">
                                <?php if ($activity['type'] === 'borrow'): ?>
                                📚
                                <?php else: ?>
                                📅
                                <?php endif; ?>
                            </div>
                            <div class="activity-details">
                                <div class="activity-title">
                                    <?php echo htmlspecialchars($activity['title']); ?>
                                </div>
                                <div class="activity-meta">
                                    <span><?php echo date('M d, Y', strtotime($activity['date'])); ?></span>
                                    <span class="activity-status <?php echo strtolower($activity['status']); ?>">
                                        <?php echo ucfirst($activity['status']); ?>
                                    </span>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
    const csrfToken = '<?php echo $csrf_token; ?>';

    // Toggle edit form
    document.getElementById('editProfileBtn').addEventListener('click', () => {
        document.getElementById('editProfileForm').style.display = 'block';
        document.getElementById('editProfileBtn').style.display = 'none';
    });

    document.getElementById('cancelEdit').addEventListener('click', () => {
        document.getElementById('editProfileForm').style.display = 'none';
        document.getElementById('editProfileBtn').style.display = 'flex';
        document.getElementById('message').style.display = 'none';
    });

    function showMessage(type, text) {
        const messageEl = document.getElementById('message');
        messageEl.className = `message ${type}`;
        messageEl.textContent = text;
        messageEl.style.display = 'block';
        
        setTimeout(() => {
            if (type === 'success') {
                messageEl.style.display = 'none';
            }
        }, 3000);
    }

    async function updateProfile() {
        const uid = document.getElementById('editUserId').value;
        const pid = document.getElementById('editPatronId').value;
        const name = document.getElementById('editName').value.trim();
        const email = document.getElementById('editEmail').value.trim();
        const phone = document.getElementById('editPhone').value.trim();
        const address = document.getElementById('editAddress').value.trim();
        const department = document.getElementById('editDepartment').value.trim();
        const course = document.getElementById('editCourse').value.trim();
        const yearLevel = document.getElementById('editYearLevel').value.trim();
        const semester = document.getElementById('editSemester').value.trim();

        // Basic validation
        if (!name || !email) {
            showMessage('error', 'Name and email are required');
            return;
        }

        if (!email.includes('@') || !email.includes('.')) {
            showMessage('error', 'Please enter a valid email address');
            return;
        }

        const loadingEl = document.getElementById('loading');
        const saveBtn = document.getElementById('saveEdit');
        
        loadingEl.style.display = 'block';
        saveBtn.disabled = true;

        try {
            // Update users table
            const userResponse = await fetch('../api/dispatch.php?resource=users&id=' + uid, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: { 
                    'Content-Type': 'application/json', 
                    'X-CSRF-Token': csrfToken 
                },
                body: JSON.stringify({ 
                    name: name, 
                    email: email, 
                    phone: phone 
                })
            });

            if (!userResponse.ok) {
                throw new Error('Failed to update user information');
            }

            // Update patrons table if patronId exists
            if (pid && pid !== '0') {
                const patronData = {
                    address: address,
                    department: department,
                    course: course,
                    year_level: yearLevel,
                    semester: semester
                };

                const patronResponse = await fetch('../api/dispatch.php?resource=patrons&id=' + pid, {
                    method: 'PUT',
                    credentials: 'same-origin',
                    headers: { 
                        'Content-Type': 'application/json', 
                        'X-CSRF-Token': csrfToken 
                    },
                    body: JSON.stringify(patronData)
                });

                if (!patronResponse.ok) {
                    throw new Error('Failed to update patron information');
                }
            }

            showMessage('success', 'Profile updated successfully');
            
            // Refresh page after a short delay
            setTimeout(() => {
                location.reload();
            }, 1500);

        } catch (err) {
            showMessage('error', err.message || 'Failed to update profile');
            console.error('Update error:', err);
        } finally {
            loadingEl.style.display = 'none';
            saveBtn.disabled = false;
        }
    }

    document.getElementById('saveEdit').addEventListener('click', updateProfile);

    // Allow form submission with Enter key
    document.getElementById('editProfileForm').addEventListener('keypress', (e) => {
        if (e.key === 'Enter' && e.target.tagName !== 'TEXTAREA') {
            e.preventDefault();
            updateProfile();
        }
    });
    </script>

    <?php include __DIR__ . '/_footer.php'; ?>
</body>
</html>