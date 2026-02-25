<?php
// Enhanced Change Password Page with OTP Verification
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();

// PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/Exception.php';
require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/SMTP.php';

// Generate CSRF token
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$csrf_token = $_SESSION['csrf_token'] ?? '';
if (empty($csrf_token)) {
    $csrf_token = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $csrf_token;
}

$user = current_user();
$pdo = DB::conn();

// Check if user has default password (for students)
$stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
$userData = $stmt->fetch();
$hasDefaultPassword = password_verify('0000', $userData['password_hash'] ?? '');

$activeTab = 'password';

/**
 * Generate a random OTP in format ABC123 (3 letters + 3 numbers)
 */
function generate_otp(): string {
    $letters = '';
    for ($i = 0; $i < 3; $i++) {
        $letters .= chr(rand(65, 90)); // A-Z
    }
    $numbers = str_pad((string)rand(0, 999), 3, '0', STR_PAD_LEFT);
    return $letters . $numbers;
}

/**
 * Send OTP via email using PHPMailer
 */
function send_otp_email(string $email, string $otp_code, string $name = ''): bool {
    $mail = new PHPMailer(true);
    
    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = 'Stephenviray12@gmail.com';
        $mail->Password   = 'bubr nckn tgqf lvus';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        
        // Recipients
        $mail->setFrom('Stephenviray12@gmail.com', APP_NAME . ' Security');
        $mail->addAddress($email, $name);
        
        // Content
        $mail->isHTML(true);
        $mail->Subject = 'Password Change Verification Code';
        $mail->Body = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; text-align: center; border-radius: 10px 10px 0 0; }
                .content { background: #f9f9f9; padding: 30px; border: 1px solid #ddd; border-radius: 0 0 10px 10px; }
                .otp-code { font-size: 32px; font-weight: bold; color: #667eea; text-align: center; padding: 20px; background: #fff; border-radius: 10px; margin: 20px 0; letter-spacing: 5px; }
                .footer { text-align: center; margin-top: 20px; color: #888; font-size: 12px; }
                .warning { color: #e74c3c; font-size: 14px; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>" . APP_NAME . " Password Change Verification</h2>
                </div>
                <div class='content'>
                    <p>Hello " . htmlspecialchars($name ?: 'User') . ",</p>
                    <p>You have requested to change your password. Use the verification code below:</p>
                    
                    <div class='otp-code'>" . $otp_code . "</div>
                    
                    <p>This code will expire in <strong>10 minutes</strong>.</p>
                    
                    <p class='warning'>If you didn't request this password change, please contact support immediately.</p>
                    
                    <hr>
                    
                    <p><strong>Security Tips:</strong></p>
                    <ul>
                        <li>Never share this code with anyone</li>
                        <li>Library staff will never ask for your code</li>
                        <li>Use a strong, unique password</li>
                    </ul>
                </div>
                <div class='footer'>
                    <p>&copy; " . date('Y') . " " . APP_NAME . ". All rights reserved.</p>
                    <p>This is an automated message, please do not reply.</p>
                </div>
            </div>
        </body>
        </html>
        ";
        
        $mail->AltBody = "Your password change verification code is: $otp_code\n\nThis code will expire in 10 minutes.\n\nIf you didn't request this, please contact support.";
        
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Mailer Error: " . $mail->ErrorInfo);
        return false;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password - Library System</title>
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
            width: 80px;
            height: 80px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 32px;
            font-weight: 600;
            box-shadow: var(--shadow-lg);
            border: 4px solid white;
        }

        .avatar-badge {
            position: absolute;
            bottom: 0;
            right: 0;
            width: 20px;
            height: 20px;
            background: var(--success);
            border: 3px solid white;
            border-radius: 50%;
        }

        .header-info {
            flex: 1;
        }

        .header-info h1 {
            font-size: 1.75rem;
            font-weight: 700;
            color: var(--gray-800);
            margin-bottom: 4px;
        }

        .header-info .role-badge {
            display: inline-flex;
            align-items: center;
            padding: 4px 12px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 30px;
            font-size: 0.75rem;
            font-weight: 500;
            text-transform: capitalize;
            box-shadow: var(--shadow-md);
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

        /* Password Form */
        .password-container {
            padding: 32px;
            max-width: 600px;
        }

        .password-form {
            background: var(--gray-50);
            border: 1px solid var(--gray-200);
            border-radius: var(--radius-lg);
            padding: 32px;
        }

        .info-box {
            background: linear-gradient(135deg, #667eea10 0%, #764ba210 100%);
            border: 1px solid var(--primary-light);
            border-radius: var(--radius);
            padding: 16px;
            margin-bottom: 24px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
        }

        .info-box svg {
            color: var(--primary);
            flex-shrink: 0;
        }

        .info-box p {
            color: var(--gray-700);
            font-size: 0.95rem;
            line-height: 1.5;
        }

        .info-box strong {
            color: var(--primary);
        }

        .form-group {
            margin-bottom: 24px;
        }

        .form-group label {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.875rem;
            font-weight: 500;
            color: var(--gray-700);
            margin-bottom: 8px;
        }

        .form-group label svg {
            color: var(--primary);
        }

        .form-input {
            width: 100%;
            padding: 14px 18px;
            border: 2px solid var(--gray-200);
            border-radius: var(--radius);
            font-size: 1rem;
            transition: var(--transition);
            background: white;
        }

        .form-input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }

        .form-input.error {
            border-color: var(--danger);
        }

        .form-input[readonly] {
            background: var(--gray-100);
            cursor: not-allowed;
        }

        .password-strength {
            height: 4px;
            background: var(--gray-200);
            border-radius: 2px;
            margin-top: 8px;
            overflow: hidden;
        }

        .strength-meter {
            height: 100%;
            width: 0%;
            border-radius: 2px;
            transition: width 0.3s ease;
        }

        .strength-meter.weak {
            background: var(--danger);
        }

        .strength-meter.medium {
            background: var(--warning);
        }

        .strength-meter.strong {
            background: var(--success);
        }

        .hint {
            font-size: 0.75rem;
            color: var(--gray-500);
            margin-top: 6px;
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .hint svg {
            width: 14px;
            height: 14px;
        }

        /* OTP Modal */
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            animation: fadeIn 0.3s ease;
        }

        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }

        .modal-content {
            position: relative;
            background-color: white;
            margin: 10% auto;
            width: 90%;
            max-width: 450px;
            border-radius: var(--radius-xl);
            box-shadow: var(--shadow-xl);
            animation: slideIn 0.3s ease;
            overflow: hidden;
        }

        @keyframes slideIn {
            from {
                transform: translateY(-50px);
                opacity: 0;
            }
            to {
                transform: translateY(0);
                opacity: 1;
            }
        }

        .modal-header {
            padding: 24px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            text-align: center;
        }

        .modal-header h2 {
            font-size: 1.5rem;
            margin-bottom: 8px;
        }

        .modal-header p {
            font-size: 0.95rem;
            opacity: 0.9;
        }

        .modal-body {
            padding: 32px;
        }

        .otp-input-group {
            display: flex;
            gap: 10px;
            justify-content: center;
            margin-bottom: 24px;
        }

        .otp-input {
            width: 50px;
            height: 60px;
            text-align: center;
            font-size: 24px;
            font-weight: 600;
            border: 2px solid var(--gray-200);
            border-radius: var(--radius);
            transition: var(--transition);
            background: white;
        }

        .otp-input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }

        .timer {
            text-align: center;
            font-size: 0.875rem;
            color: var(--gray-500);
            margin-bottom: 16px;
        }

        .timer strong {
            color: var(--primary);
            font-size: 1.125rem;
        }

        .resend-link {
            text-align: center;
            margin-top: 16px;
        }

        .resend-link a {
            color: var(--primary);
            text-decoration: none;
            font-size: 0.875rem;
            font-weight: 500;
            cursor: pointer;
        }

        .resend-link a:hover {
            text-decoration: underline;
        }

        .resend-link a.disabled {
            color: var(--gray-400);
            pointer-events: none;
            cursor: not-allowed;
        }

        .modal-actions {
            display: flex;
            gap: 12px;
            margin-top: 24px;
        }

        .btn-primary {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 14px 24px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: var(--radius);
            font-weight: 600;
            font-size: 1rem;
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
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 14px 24px;
            background: var(--gray-200);
            color: var(--gray-700);
            border: none;
            border-radius: var(--radius);
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            transition: var(--transition);
        }

        .btn-secondary:hover {
            background: var(--gray-300);
        }

        .btn-secondary:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        /* Messages */
        .message {
            padding: 16px 20px;
            border-radius: var(--radius);
            margin-bottom: 24px;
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

        .spinner-small {
            width: 20px;
            height: 20px;
            border: 2px solid rgba(255, 255, 255, 0.3);
            border-top: 2px solid white;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .email-display {
            background: var(--primary-light);
            border-radius: var(--radius);
            padding: 12px 16px;
            margin-bottom: 20px;
            font-size: 0.95rem;
            color: var(--gray-700);
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .email-display svg {
            color: var(--primary);
        }

        .email-display strong {
            color: var(--primary);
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
                    <a href="profile_details.php" class="profile-nav-item">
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
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                        </svg>
                        Change Password
                    </h2>
                </div>

                <div class="password-container">
                    <div class="message" id="message"></div>

                    <?php if ($hasDefaultPassword && $user['role'] === 'student'): ?>
                    <div class="info-box">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="12" x2="12" y2="16"/>
                            <line x1="12" y1="8" x2="12.01" y2="8"/>
                        </svg>
                        <div>
                            <p><strong>Security Notice:</strong> You are currently using the default password (0000).</p>
                            <p style="margin-top: 4px; font-size: 0.875rem;">For security reasons, please change your password immediately.</p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="password-form">
                        <form id="pwdForm" onsubmit="event.preventDefault(); requestOTP();">
                            <div class="form-group">
                                <label for="curPwd">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                                        <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                    </svg>
                                    Current Password
                                </label>
                                <input id="curPwd" type="password" class="form-input" 
                                       placeholder="Enter your current password" 
                                       value="<?php echo $hasDefaultPassword ? '0000' : ''; ?>"
                                       <?php echo $hasDefaultPassword ? 'readonly' : ''; ?>>
                                <?php if ($hasDefaultPassword): ?>
                                <div class="hint">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <line x1="12" y1="8" x2="12" y2="12"/>
                                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                                    </svg>
                                    Using default password: 0000
                                </div>
                                <?php endif; ?>
                            </div>

                            <div class="form-group">
                                <label for="newPwd">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                                        <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                        <line x1="12" y1="15" x2="12" y2="17"/>
                                    </svg>
                                    New Password
                                </label>
                                <input id="newPwd" type="password" class="form-input" 
                                       placeholder="At least 8 characters" required
                                       oninput="updatePasswordStrength(this.value)">
                                <div class="password-strength">
                                    <div class="strength-meter" id="strengthMeter"></div>
                                </div>
                                <div class="hint">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <polyline points="12 6 12 12 16 14"/>
                                    </svg>
                                    Password must be at least 8 characters with uppercase, number, and special character
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="cnfPwd">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                                        <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                        <polyline points="9 14 11 16 15 12"/>
                                    </svg>
                                    Confirm New Password
                                </label>
                                <input id="cnfPwd" type="password" class="form-input" 
                                       placeholder="Re-enter new password" required>
                            </div>

                            <button id="btnRequestOTP" type="button" class="btn-primary" style="width: 100%;">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <circle cx="12" cy="12" r="10"/>
                                    <polyline points="12 6 12 12 16 14"/>
                                </svg>
                                Send Verification Code
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- OTP Verification Modal -->
    <div id="otpModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Verify Your Identity</h2>
                <p>Enter the 6-digit code sent to your email</p>
            </div>
            <div class="modal-body">
                <div class="email-display" id="emailDisplay"></div>
                
                <div class="otp-input-group">
                    <input type="text" class="otp-input" maxlength="1" pattern="[A-Za-z0-9]" inputmode="text" id="otp1" autofocus>
                    <input type="text" class="otp-input" maxlength="1" pattern="[A-Za-z0-9]" inputmode="text" id="otp2">
                    <input type="text" class="otp-input" maxlength="1" pattern="[A-Za-z0-9]" inputmode="text" id="otp3">
                    <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" inputmode="numeric" id="otp4">
                    <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" inputmode="numeric" id="otp5">
                    <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" inputmode="numeric" id="otp6">
                </div>
                
                <div class="timer" id="timer">
                    Code expires in <strong id="timerDisplay">10:00</strong>
                </div>
                
                <div class="resend-link">
                    <a id="resendOTP" href="#" onclick="resendOTP(); return false;">Didn't receive code? Resend</a>
                </div>
                
                <div class="modal-actions">
                    <button class="btn-secondary" onclick="closeOTPModal()">Cancel</button>
                    <button class="btn-primary" onclick="verifyOTP()" id="verifyOTPBtn">
                        <span>Verify & Change Password</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
    // Make sure DOM is fully loaded before attaching event listeners
    document.addEventListener('DOMContentLoaded', function() {
        console.log('DOM loaded, initializing password change page');
        
        const csrfToken = '<?php echo $csrf_token; ?>';
        const userEmail = '<?php echo $user['email']; ?>';
        const userName = '<?php echo addslashes($user['name'] ?? $user['username']); ?>';
        
        let timerInterval;
        let timeLeft = 600; // 10 minutes in seconds
        let otpCode = '';
        let isResending = false;

        // Make functions globally accessible
        window.csrfToken = csrfToken;
        window.userEmail = userEmail;
        window.userName = userName;
        window.timerInterval = timerInterval;
        window.timeLeft = timeLeft;
        window.otpCode = otpCode;
        window.isResending = isResending;

        // Attach click handler to button
        const requestBtn = document.getElementById('btnRequestOTP');
        if (requestBtn) {
            console.log('Request button found, attaching click handler');
            requestBtn.addEventListener('click', function(e) {
                e.preventDefault();
                console.log('Request OTP button clicked');
                window.requestOTP();
            });
        } else {
            console.error('Request button not found!');
        }

        // Password strength update function
        window.updatePasswordStrength = function(password) {
            const meter = document.getElementById('strengthMeter');
            if (!meter) return;
            
            if (!password) {
                meter.style.width = '0%';
                meter.className = 'strength-meter';
                return;
            }

            let strength = 0;
            
            // Length check
            if (password.length >= 8) strength += 25;
            
            // Uppercase check
            if (/[A-Z]/.test(password)) strength += 25;
            
            // Number check
            if (/[0-9]/.test(password)) strength += 25;
            
            // Special character check
            if (/[^A-Za-z0-9]/.test(password)) strength += 25;

            meter.style.width = strength + '%';
            
            if (strength < 50) {
                meter.className = 'strength-meter weak';
            } else if (strength < 75) {
                meter.className = 'strength-meter medium';
            } else {
                meter.className = 'strength-meter strong';
            }
        };

        // Show message function
        window.showMessage = function(type, text) {
            const messageEl = document.getElementById('message');
            if (!messageEl) return;
            
            messageEl.className = `message ${type}`;
            messageEl.textContent = text;
            messageEl.style.display = 'block';
            
            setTimeout(() => {
                if (type === 'success') {
                    messageEl.style.display = 'none';
                }
            }, 5000);
        };

        // OTP Input handling
        document.querySelectorAll('.otp-input').forEach((input, index) => {
            input.addEventListener('input', (e) => {
                // Auto-advance to next input
                if (e.target.value.length === 1) {
                    const next = document.getElementById(`otp${index + 2}`);
                    if (next) {
                        next.focus();
                    }
                }
                
                // Collect all OTP values
                let otp = '';
                for (let i = 1; i <= 6; i++) {
                    otp += document.getElementById(`otp${i}`).value;
                }
                window.otpCode = otp;
            });

            input.addEventListener('keydown', (e) => {
                // Handle backspace
                if (e.key === 'Backspace' && !e.target.value) {
                    const prev = document.getElementById(`otp${index}`);
                    if (prev) {
                        prev.focus();
                    }
                }
            });

            // Allow only alphanumeric for first 3, digits for last 3
            input.addEventListener('keypress', (e) => {
                const char = String.fromCharCode(e.which);
                if (index < 3) {
                    // First 3 inputs: letters only
                    if (!/[A-Za-z]/.test(char)) {
                        e.preventDefault();
                    }
                } else {
                    // Last 3 inputs: numbers only
                    if (!/[0-9]/.test(char)) {
                        e.preventDefault();
                    }
                }
            });
        });

        // Timer functions
        window.startTimer = function() {
            window.timeLeft = 600; // Reset to 10 minutes
            updateTimerDisplay();
            
            if (window.timerInterval) clearInterval(window.timerInterval);
            
            window.timerInterval = setInterval(() => {
                window.timeLeft--;
                updateTimerDisplay();
                
                if (window.timeLeft <= 0) {
                    clearInterval(window.timerInterval);
                    document.getElementById('timerDisplay').textContent = 'Expired';
                    document.getElementById('resendOTP').classList.remove('disabled');
                }
            }, 1000);
        };

        function updateTimerDisplay() {
            const minutes = Math.floor(window.timeLeft / 60);
            const seconds = window.timeLeft % 60;
            const timerDisplay = document.getElementById('timerDisplay');
            if (timerDisplay) {
                timerDisplay.textContent = 
                    `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
            }
        }

        // Request OTP function
        window.requestOTP = async function() {
            console.log('requestOTP function called');
            
            const curPwd = document.getElementById('curPwd').value;
            const newPwd = document.getElementById('newPwd').value;
            const cnfPwd = document.getElementById('cnfPwd').value;
            const button = document.getElementById('btnRequestOTP');

            console.log('Validating passwords...');

            // Validation
            if (!curPwd || !newPwd || !cnfPwd) {
                window.showMessage('error', 'Please fill in all password fields');
                return;
            }

            if (newPwd !== cnfPwd) {
                window.showMessage('error', 'New passwords do not match');
                return;
            }

            if (newPwd.length < 8) {
                window.showMessage('error', 'New password must be at least 8 characters long');
                return;
            }

            if (curPwd === newPwd) {
                window.showMessage('error', 'New password must be different from current password');
                return;
            }

            // Store passwords for later use
            sessionStorage.setItem('temp_curPwd', curPwd);
            sessionStorage.setItem('temp_newPwd', newPwd);

            // Disable button and show loading
            const originalText = button.innerHTML;
            button.innerHTML = '<div class="spinner-small"></div> Sending Code...';
            button.disabled = true;

            try {
                console.log('Sending OTP request to server...');
                
                // Call API to send OTP
                const response = await fetch('../api/auth.php?action=send_password_otp', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': window.csrfToken
                    },
                    body: JSON.stringify({
                        user_id: <?php echo $user['id']; ?>,
                        email: window.userEmail,
                        name: window.userName
                    })
                });

                const data = await response.json();
                console.log('Server response:', data);

                if (!response.ok) {
                    throw new Error(data.error || 'Failed to send verification code');
                }

                // Show OTP modal
                const emailDisplay = document.getElementById('emailDisplay');
                if (emailDisplay) {
                    emailDisplay.innerHTML = `
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
                            <polyline points="22,6 12,13 2,6"/>
                        </svg>
                        Code sent to <strong>${data.email || 'your email'}</strong>
                    `;
                }
                
                const otpModal = document.getElementById('otpModal');
                if (otpModal) {
                    otpModal.style.display = 'block';
                    document.body.style.overflow = 'hidden';
                }
                
                // Clear OTP inputs
                for (let i = 1; i <= 6; i++) {
                    const input = document.getElementById(`otp${i}`);
                    if (input) input.value = '';
                }
                
                const firstOtp = document.getElementById('otp1');
                if (firstOtp) firstOtp.focus();
                
                // Start timer
                window.startTimer();
                
                // Enable resend link
                const resendLink = document.getElementById('resendOTP');
                if (resendLink) resendLink.classList.remove('disabled');

            } catch (err) {
                console.error('OTP request error:', err);
                window.showMessage('error', err.message || 'Failed to send verification code');
            } finally {
                button.innerHTML = originalText;
                button.disabled = false;
            }
        };

        // Verify OTP function
        window.verifyOTP = async function() {
            if (window.otpCode.length !== 6) {
                window.showMessage('error', 'Please enter the complete 6-digit code');
                return;
            }

            const verifyBtn = document.getElementById('verifyOTPBtn');
            const originalText = verifyBtn.innerHTML;
            verifyBtn.innerHTML = '<div class="spinner-small"></div> Verifying...';
            verifyBtn.disabled = true;

            try {
                console.log('Verifying OTP...');
                
                // Verify OTP
                const response = await fetch('../api/auth.php?action=verify_password_otp', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': window.csrfToken
                    },
                    body: JSON.stringify({
                        user_id: <?php echo $user['id']; ?>,
                        otp_code: window.otpCode
                    })
                });

                const data = await response.json();
                console.log('OTP verification response:', data);

                if (!response.ok) {
                    throw new Error(data.error || 'Invalid verification code');
                }

                // If OTP verified, proceed with password change
                const curPwd = sessionStorage.getItem('temp_curPwd');
                const newPwd = sessionStorage.getItem('temp_newPwd');

                console.log('Changing password...');
                
                const pwdResponse = await fetch('../api/auth.php?action=change_password', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': window.csrfToken
                    },
                    body: JSON.stringify({
                        current_password: curPwd,
                        new_password: newPwd,
                        confirm_password: newPwd
                    })
                });

                const pwdData = await pwdResponse.json();

                if (!pwdResponse.ok) {
                    throw new Error(pwdData.error || 'Password change failed');
                }

                // Success
                window.showMessage('success', 'Password changed successfully!');
                
                // Clear stored passwords
                sessionStorage.removeItem('temp_curPwd');
                sessionStorage.removeItem('temp_newPwd');
                
                // Clear form
                document.getElementById('curPwd').value = '';
                document.getElementById('newPwd').value = '';
                document.getElementById('cnfPwd').value = '';
                document.getElementById('strengthMeter').style.width = '0%';
                
                // Close modal
                closeOTPModal();
                
                // Redirect to profile after delay
                setTimeout(() => {
                    window.location.href = 'profile_details.php';
                }, 2000);

            } catch (err) {
                console.error('OTP verification error:', err);
                window.showMessage('error', err.message || 'Verification failed');
            } finally {
                verifyBtn.innerHTML = originalText;
                verifyBtn.disabled = false;
            }
        };

        // Resend OTP function
        window.resendOTP = async function() {
            if (window.isResending) return;
            
            window.isResending = true;
            const resendLink = document.getElementById('resendOTP');
            resendLink.classList.add('disabled');
            resendLink.textContent = 'Sending...';

            try {
                console.log('Resending OTP...');
                
                const response = await fetch('../api/auth.php?action=send_password_otp', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': window.csrfToken
                    },
                    body: JSON.stringify({
                        user_id: <?php echo $user['id']; ?>,
                        email: window.userEmail,
                        name: window.userName,
                        resend: true
                    })
                });

                const data = await response.json();

                if (!response.ok) {
                    throw new Error(data.error || 'Failed to resend code');
                }

                // Reset timer
                window.startTimer();
                
                // Clear OTP inputs
                for (let i = 1; i <= 6; i++) {
                    const input = document.getElementById(`otp${i}`);
                    if (input) input.value = '';
                }
                
                const firstOtp = document.getElementById('otp1');
                if (firstOtp) firstOtp.focus();
                
                window.showMessage('info', 'New verification code sent to your email');

            } catch (err) {
                console.error('Resend error:', err);
                window.showMessage('error', err.message || 'Failed to resend code');
            } finally {
                window.isResending = false;
                resendLink.textContent = "Didn't receive code? Resend";
                resendLink.classList.remove('disabled');
            }
        };

        // Close modal function
        window.closeOTPModal = function() {
            const modal = document.getElementById('otpModal');
            if (modal) {
                modal.style.display = 'none';
                document.body.style.overflow = 'auto';
            }
            if (window.timerInterval) {
                clearInterval(window.timerInterval);
            }
        };

        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('otpModal');
            if (event.target === modal) {
                closeOTPModal();
            }
        };
    });
    </script>

    <?php include __DIR__ . '/_footer.php'; ?>
</body>
</html>