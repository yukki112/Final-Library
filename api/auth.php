<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/audit.php';

// PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/Exception.php';
require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/SMTP.php';

start_app_session();

// -------------------------------------------------------------------------
// Robust error handling for the authentication API.
set_exception_handler(function (Throwable $e): void {
    http_response_code(500);
    header('Content-Type: application/json');
    $msg = $e->getMessage();
    echo json_encode(['error' => 'Server error: ' . $msg], JSON_UNESCAPED_UNICODE);
    exit;
});
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): void {
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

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
        $mail->Subject = 'Your Login Verification Code';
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
                    <h2>" . APP_NAME . " Login Verification</h2>
                </div>
                <div class='content'>
                    <p>Hello " . htmlspecialchars($name ?: 'User') . ",</p>
                    <p>You have requested to log in to the Library Management System. Use the verification code below:</p>
                    
                    <div class='otp-code'>" . $otp_code . "</div>
                    
                    <p>This code will expire in <strong>10 minutes</strong>.</p>
                    
                    <p class='warning'>If you didn't request this login, please ignore this email or contact support immediately.</p>
                    
                    <hr>
                    
                    <p><strong>Security Tips:</strong></p>
                    <ul>
                        <li>Never share this code with anyone</li>
                        <li>Library staff will never ask for your code</li>
                        <li>Always log out when using public computers</li>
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
        
        $mail->AltBody = "Your login verification code is: $otp_code\n\nThis code will expire in 10 minutes.\n\nIf you didn't request this login, please ignore this email.";
        
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Mailer Error: " . $mail->ErrorInfo);
        return false;
    }
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    $action = $_GET['action'] ?? 'login';
    
    if ($action === 'login') {
        $body = read_json_body();
        $username = $body['username'] ?? '';
        $password = $body['password'] ?? '';
        $remember = !empty($body['remember']);
        
        if (!$username || !$password) {
            json_response(['error' => 'Username and password required'], 400);
        }
        
        // First, try to find user by username or student_id
        $pdo = DB::conn();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE (username = ? OR student_id = ?) AND status = "active" LIMIT 1');
        $stmt->execute([$username, $username]);
        $user = $stmt->fetch();
        
        if (!$user) {
            json_response(['error' => 'Invalid credentials'], 401);
        }
        
        $valid_password = false;
        
        // Check password based on role
        if (in_array($user['role'], ['student', 'non_staff'])) {
            // For students, allow both regular password and default '0000'
            $valid_password = password_verify($password, $user['password_hash']);
            
            // Also check if using default password '0000'
            if (!$valid_password && $password === '0000') {
                // Check if the hash is actually for '0000'
                $valid_password = password_verify('0000', $user['password_hash']);
            }
            
            if (!$valid_password) {
                json_response(['error' => 'Invalid credentials'], 401);
            }
        } else {
            // For staff/admin, only check password hash
            $valid_password = password_verify($password, $user['password_hash']);
            
            // Fallback for admin with default password
            if (!$valid_password) {
                if ($user['username'] === 'admin' && $password === 'admin123') {
                    $valid_password = true;
                } else {
                    json_response(['error' => 'Invalid credentials'], 401);
                }
            }
        }
        
        // Generate OTP (3 letters + 3 numbers)
        $otp_code = generate_otp();
        $expires_at = (new DateTime('+10 minutes'))->format('Y-m-d H:i:s');
        
        // Store OTP in database
        $updateStmt = $pdo->prepare('UPDATE users SET otp_code = ?, otp_expires_at = ?, otp_attempts = 0 WHERE id = ?');
        $updateStmt->execute([$otp_code, $expires_at, $user['id']]);
        
        // Send OTP via email
        $email_sent = send_otp_email($user['email'], $otp_code, $user['name'] ?: $user['username']);
        
        if (!$email_sent) {
            error_log("Failed to send OTP email to: " . $user['email']);
            // Still proceed, but log the error
        }
        
        audit('otp_sent', 'auth', $user['id'], ['username' => $user['username'], 'email' => $user['email']]);
        
        // Return response to show OTP modal
        json_response([
            'status' => 'otp_required', 
            'user_id' => (int)$user['id'],
            'email' => mask_email($user['email']),
            'message' => 'Verification code sent to your email'
        ]);
        
    } elseif ($action === 'verify_otp') {
        $body = read_json_body();
        $user_id = (int)($body['user_id'] ?? 0);
        $otp_code = $body['otp_code'] ?? '';
        $remember = !empty($body['remember']);
        
        if (!$user_id || !$otp_code) {
            json_response(['error' => 'User ID and OTP code required'], 400);
        }
        
        $pdo = DB::conn();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND status = "active" LIMIT 1');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();
        
        if (!$user) {
            json_response(['error' => 'Invalid user'], 404);
        }
        
        // Check OTP
        if (!$user['otp_code'] || !$user['otp_expires_at']) {
            json_response(['error' => 'No OTP code found. Please login again.'], 401);
        }
        
        // Check if expired
        if (new DateTime() > new DateTime($user['otp_expires_at'])) {
            json_response(['error' => 'OTP code has expired. Please login again.'], 401);
        }
        
        // Check attempts (prevent brute force)
        if ($user['otp_attempts'] >= 5) {
            json_response(['error' => 'Too many failed attempts. Please login again.'], 429);
        }
        
        // Verify OTP
        if (!hash_equals($user['otp_code'], $otp_code)) {
            // Increment attempts
            $pdo->prepare('UPDATE users SET otp_attempts = otp_attempts + 1 WHERE id = ?')
                ->execute([$user_id]);
            
            json_response(['error' => 'Invalid OTP code'], 401);
        }
        
        // Clear OTP
        $pdo->prepare('UPDATE users SET otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?')
            ->execute([$user_id]);
        
        // Add last_login column if it doesn't exist
        try {
            $pdo->query("SELECT last_login FROM users LIMIT 1");
        } catch (Throwable $e) {
            // Column doesn't exist, add it
            $pdo->exec("ALTER TABLE users ADD COLUMN last_login DATETIME NULL DEFAULT NULL AFTER updated_at");
        }
        
        // Log the login time
        $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')
            ->execute([$user_id]);
        
        login_user($user);
        audit('login', 'auth', $user['id'], [
            'role' => $user['role'], 
            'student_id' => $user['student_id'] ?? '',
            'otp_verified' => true
        ]);
        
        if ($remember && in_array($user['role'], ['student','non_staff'], true)) {
            issue_remember_token((int)$user['id']);
        }
        
        json_response([
            'success' => true,
            'user' => current_user(), 
            'csrf' => csrf_token()
        ]);
        
    } elseif ($action === 'resend_otp') {
        $body = read_json_body();
        $user_id = (int)($body['user_id'] ?? 0);
        
        if (!$user_id) {
            json_response(['error' => 'User ID required'], 400);
        }
        
        $pdo = DB::conn();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND status = "active" LIMIT 1');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();
        
        if (!$user) {
            json_response(['error' => 'Invalid user'], 404);
        }
        
        // Check rate limiting (prevent spam)
        if ($user['otp_expires_at']) {
            $expiry = new DateTime($user['otp_expires_at']);
            $now = new DateTime();
            $diff = $now->diff($expiry);
            
            // If OTP is still valid and less than 1 minute has passed, prevent resend
            if ($expiry > $now && $diff->i < 1 && $diff->s < 30) {
                json_response([
                    'error' => 'Please wait before requesting another code',
                    'wait_seconds' => 30 - $diff->s
                ], 429);
            }
        }
        
        // Generate new OTP
        $otp_code = generate_otp();
        $expires_at = (new DateTime('+10 minutes'))->format('Y-m-d H:i:s');
        
        // Store OTP in database
        $updateStmt = $pdo->prepare('UPDATE users SET otp_code = ?, otp_expires_at = ?, otp_attempts = 0 WHERE id = ?');
        $updateStmt->execute([$otp_code, $expires_at, $user['id']]);
        
        // Send OTP via email
        $email_sent = send_otp_email($user['email'], $otp_code, $user['name'] ?: $user['username']);
        
        audit('otp_resend', 'auth', $user['id'], ['username' => $user['username']]);
        
        json_response([
            'success' => true,
            'message' => 'New verification code sent to your email',
            'email' => mask_email($user['email'])
        ]);
        
    } elseif ($action === 'send_password_otp') {
        // Send OTP for password change
        $body = read_json_body();
        $user_id = (int)($body['user_id'] ?? 0);
        $email = $body['email'] ?? '';
        $name = $body['name'] ?? '';
        $resend = !empty($body['resend']);
        
        if (!$user_id || !$email) {
            json_response(['error' => 'User ID and email required'], 400);
        }
        
        $pdo = DB::conn();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND status = "active" LIMIT 1');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();
        
        if (!$user) {
            json_response(['error' => 'Invalid user'], 404);
        }
        
        // Check rate limiting (prevent spam)
        if ($user['otp_expires_at'] && !$resend) {
            $expiry = new DateTime($user['otp_expires_at']);
            $now = new DateTime();
            
            // If OTP is still valid and less than 1 minute has passed, prevent resend
            if ($expiry > $now && $now->diff($expiry)->i < 1 && $now->diff($expiry)->s < 30) {
                json_response([
                    'error' => 'Please wait before requesting another code',
                    'wait_seconds' => 30 - $now->diff($expiry)->s
                ], 429);
            }
        }
        
        // Generate new OTP
        $otp_code = generate_otp();
        $expires_at = (new DateTime('+10 minutes'))->format('Y-m-d H:i:s');
        
        // Store OTP in database
        $updateStmt = $pdo->prepare('UPDATE users SET otp_code = ?, otp_expires_at = ?, otp_attempts = 0 WHERE id = ?');
        $updateStmt->execute([$otp_code, $expires_at, $user['id']]);
        
        // Send OTP via email
        $email_sent = send_otp_email($email, $otp_code, $name ?: $user['name'] ?: $user['username']);
        
        audit('password_otp_sent', 'auth', $user['id'], ['username' => $user['username']]);
        
        json_response([
            'success' => true,
            'message' => 'Verification code sent to your email',
            'email' => mask_email($email)
        ]);
        
    } elseif ($action === 'verify_password_otp') {
        // Verify OTP for password change
        $body = read_json_body();
        $user_id = (int)($body['user_id'] ?? 0);
        $otp_code = $body['otp_code'] ?? '';
        
        if (!$user_id || !$otp_code) {
            json_response(['error' => 'User ID and OTP code required'], 400);
        }
        
        $pdo = DB::conn();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND status = "active" LIMIT 1');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();
        
        if (!$user) {
            json_response(['error' => 'Invalid user'], 404);
        }
        
        // Check OTP
        if (!$user['otp_code'] || !$user['otp_expires_at']) {
            json_response(['error' => 'No OTP code found. Please request a new code.'], 401);
        }
        
        // Check if expired
        if (new DateTime() > new DateTime($user['otp_expires_at'])) {
            json_response(['error' => 'OTP code has expired. Please request a new code.'], 401);
        }
        
        // Check attempts (prevent brute force)
        if ($user['otp_attempts'] >= 5) {
            json_response(['error' => 'Too many failed attempts. Please request a new code.'], 429);
        }
        
        // Verify OTP
        if (!hash_equals($user['otp_code'], $otp_code)) {
            // Increment attempts
            $pdo->prepare('UPDATE users SET otp_attempts = otp_attempts + 1 WHERE id = ?')
                ->execute([$user_id]);
            
            json_response(['error' => 'Invalid OTP code'], 401);
        }
        
        // Clear OTP
        $pdo->prepare('UPDATE users SET otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?')
            ->execute([$user_id]);
        
        audit('password_otp_verified', 'auth', $user['id']);
        
        json_response([
            'success' => true,
            'message' => 'OTP verified successfully'
        ]);
        
    } elseif ($action === 'sync_student') {
        // API endpoint to sync student from HR system
        $body = read_json_body();
        $student_id = $body['student_id'] ?? '';
        $student_data = $body['student_data'] ?? null;
        
        if (!$student_id) {
            json_response(['error' => 'Student ID required'], 400);
        }
        
        try {
            $pdo = DB::conn();
            
            // Check if student exists in HR API if data not provided
            if (!$student_data) {
                $api_url = 'https://ttm.qcprotektado.com/api/students.php';
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $api_url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_TIMEOUT, 10);
                
                $response = curl_exec($ch);
                curl_close($ch);
                
                $data = json_decode($response, true);
                
                if (isset($data['records']) && is_array($data['records'])) {
                    foreach ($data['records'] as $student) {
                        if ($student['student_id'] == $student_id) {
                            $student_data = $student;
                            break;
                        }
                    }
                }
            }
            
            if (!$student_data) {
                json_response(['error' => 'Student not found in HR system'], 404);
            }
            
            // Check if patron exists
            $stmt = $pdo->prepare('SELECT id FROM patrons WHERE library_id = ?');
            $stmt->execute([$student_id]);
            $patron = $stmt->fetch();
            
            if (!$patron) {
                // Create new patron
                $stmt = $pdo->prepare('INSERT INTO patrons 
                    (name, library_id, email, phone, semester, department, status, membership_date)
                    VALUES (?, ?, ?, ?, ?, ?, "active", CURDATE())');
                
                $department = !empty($student_data['section']) ? $student_data['section'] : 'N/A';
                if (!empty($student_data['year_level'])) {
                    $department .= ' - Year ' . $student_data['year_level'];
                }
                
                $stmt->execute([
                    $student_data['full_name'] ?? 'Student',
                    $student_id,
                    $student_data['email'] ?? '',
                    $student_data['contact_no'] ?? '',
                    $student_data['semester'] ?? '1st Semester',
                    $department,
                ]);
                
                $patron_id = $pdo->lastInsertId();
            } else {
                $patron_id = $patron['id'];
                
                // Update existing patron info
                $stmt = $pdo->prepare('UPDATE patrons SET 
                    name = ?, email = ?, phone = ?, semester = ?, department = ?
                    WHERE library_id = ?');
                
                $department = !empty($student_data['section']) ? $student_data['section'] : 'N/A';
                if (!empty($student_data['year_level'])) {
                    $department .= ' - Year ' . $student_data['year_level'];
                }
                
                $stmt->execute([
                    $student_data['full_name'] ?? 'Student',
                    $student_data['email'] ?? '',
                    $student_data['contact_no'] ?? '',
                    $student_data['semester'] ?? '1st Semester',
                    $department,
                    $student_id
                ]);
            }
            
            // Check if user exists
            $stmt = $pdo->prepare('SELECT id, password_hash FROM users WHERE student_id = ? OR username = ?');
            $stmt->execute([$student_id, $student_id]);
            $user = $stmt->fetch();
            
            if (!$user) {
                // Create new user with default password '0000'
                $default_password_hash = password_hash('0000', PASSWORD_DEFAULT);
                
                $stmt = $pdo->prepare('INSERT INTO users 
                    (username, password_hash, email, name, phone, student_id, patron_id, role, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, "student", "active")');
                
                $stmt->execute([
                    $student_id,
                    $default_password_hash,
                    $student_data['email'] ?? $student_id . '@university.edu',
                    $student_data['full_name'] ?? 'Student',
                    $student_data['contact_no'] ?? '',
                    $student_id,
                    $patron_id
                ]);
                
                $user_id = $pdo->lastInsertId();
                $action_type = 'created';
            } else {
                // Update existing user - only if password is still default
                if (password_verify('0000', $user['password_hash'])) {
                    $stmt = $pdo->prepare('UPDATE users SET 
                        name = ?, email = ?, phone = ?, patron_id = ?
                        WHERE id = ?');
                    
                    $stmt->execute([
                        $student_data['full_name'] ?? 'Student',
                        $student_data['email'] ?? $student_id . '@university.edu',
                        $student_data['contact_no'] ?? '',
                        $patron_id,
                        $user['id']
                    ]);
                } else {
                    // Don't update if user changed their password
                    $stmt = $pdo->prepare('UPDATE users SET patron_id = ? WHERE id = ?');
                    $stmt->execute([$patron_id, $user['id']]);
                }
                
                $user_id = $user['id'];
                $action_type = 'updated';
            }
            
            audit('sync_student', 'users', $user_id, [
                'student_id' => $student_id,
                'action' => $action_type
            ]);
            
            json_response([
                'success' => true,
                'message' => 'Student account ' . $action_type . ' successfully',
                'user_id' => $user_id
            ]);
            
        } catch (Exception $e) {
            json_response(['error' => 'Sync failed: ' . $e->getMessage()], 500);
        }
        
    } elseif ($action === 'logout') {
        require_csrf();
        audit('logout','auth');
        logout_user();
        json_response(['ok' => true]);
        
    } elseif ($action === 'change_password') {
        require_csrf();
        if (!is_logged_in()) {
            json_response(['error' => 'Unauthorized'], 401);
        }
        
        $body = read_json_body();
        $current = (string)($body['current_password'] ?? '');
        $new = (string)($body['new_password'] ?? '');
        $confirm = (string)($body['confirm_password'] ?? '');
        
        if ($new !== $confirm) {
            json_response(['error' => 'Passwords do not match'], 422);
        }
        
        if (strlen($new) < 8) {
            json_response(['error' => 'Password must be at least 8 characters'], 422);
        }
        
        $me = current_user();
        $pdo = DB::conn();
        $stmt = $pdo->prepare('SELECT id, password_hash FROM users WHERE id = ?');
        $stmt->execute([$me['id']]);
        $row = $stmt->fetch();
        
        if (!$row) {
            json_response(['error' => 'User not found'], 404);
        }
        
        // Special handling for students with default password '0000'
        if ($me['role'] === 'student' || $me['role'] === 'non_staff') {
            $is_default_password = password_verify('0000', $row['password_hash']);
            
            if ($is_default_password && $current === '0000') {
                // Allow password change from default
                $hash = password_hash($new, PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([$hash, $me['id']]);
                
                audit('password_change','auth', (int)$me['id'], ['from_default' => true]);
                json_response(['ok' => true, 'from_default' => true]);
            }
        }
        
        if (!password_verify($current, $row['password_hash'])) {
            json_response(['error' => 'Current password is incorrect'], 401);
        }
        
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([$hash, $me['id']]);
        
        audit('password_change','auth', (int)$me['id']);
        json_response(['ok' => true]);
        
    } else {
        json_response(['error' => 'Unknown action'], 400);
    }
} elseif ($method === 'GET') {
    if (!is_logged_in()) {
        json_response(['user' => null]);
    }
    json_response(['user' => current_user(), 'csrf' => csrf_token()]);
}

json_response(['error' => 'Method not allowed'], 405);

/**
 * Mask email for display (e.g., s******@gmail.com)
 */
function mask_email(string $email): string {
    if (empty($email)) return '';
    
    $parts = explode('@', $email);
    if (count($parts) !== 2) return $email;
    
    $name = $parts[0];
    $domain = $parts[1];
    
    if (strlen($name) <= 2) {
        $masked_name = $name[0] . str_repeat('*', strlen($name) - 1);
    } else {
        $masked_name = $name[0] . str_repeat('*', strlen($name) - 2) . $name[strlen($name) - 1];
    }
    
    return $masked_name . '@' . $domain;
}
?>