<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

class OTPHelper {
    private $db;
    
    public function __construct() {
        $this->db = Database::getInstance();
    }
    
    /**
     * Generate a unique OTP in format: 3 capital letters + 3 numbers
     * Example: U4R12R, ABC123, XYZ789
     */
    public function generateOTP() {
        $letters = '';
        for ($i = 0; $i < 3; $i++) {
            $letters .= chr(rand(65, 90)); // A-Z
        }
        
        $numbers = '';
        for ($i = 0; $i < 3; $i++) {
            $numbers .= rand(0, 9);
        }
        
        // Shuffle to mix letters and numbers
        $combined = str_split($letters . $numbers);
        shuffle($combined);
        $otp = implode('', $combined);
        
        // Ensure it has exactly 3 letters and 3 numbers by reconstructing if needed
        $letterCount = preg_match_all('/[A-Z]/', $otp);
        if ($letterCount != 3) {
            // Regenerate if shuffle messed up the count
            return $this->generateOTP();
        }
        
        return $otp;
    }
    
    /**
     * Save OTP for user and send via email
     */
    public function sendOTP($userId, $email, $name) {
        // Generate unique OTP
        $otp = $this->generateOTP();
        
        // Set expiration (10 minutes from now)
        $expiresAt = date('Y-m-d H:i:s', strtotime('+10 minutes'));
        
        // Clear any existing OTP attempts
        $stmt = $this->db->prepare("UPDATE users SET otp_code = ?, otp_expires_at = ?, otp_attempts = 0 WHERE id = ?");
        $stmt->bind_param('ssi', $otp, $expiresAt, $userId);
        
        if (!$stmt->execute()) {
            error_log("Failed to save OTP for user {$userId}: " . $stmt->error);
            return false;
        }
        
        // Send email with OTP
        return $this->sendOTPEmail($email, $name, $otp);
    }
    
    /**
     * Send OTP via PHPMailer
     */
    private function sendOTPEmail($email, $name, $otp) {
        require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/Exception.php';
        require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/PHPMailer.php';
        require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/SMTP.php';
        
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        
        try {
            // Server settings
            $mail->isSMTP();
            $mail->Host       = 'smtp.gmail.com';
            $mail->SMTPAuth   = true;
            $mail->Username   = 'Stephenviray12@gmail.com';
            $mail->Password   = 'bubr nckn tgqf lvus'; // Your app password
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = 587;
            
            // Recipients
            $mail->setFrom('Stephenviray12@gmail.com', APP_NAME . ' Library System');
            $mail->addAddress($email, $name);
            
            // Content
            $mail->isHTML(true);
            $mail->Subject = 'Your Login Verification Code';
            
            // HTML Email Template
            $mail->Body = "
            <!DOCTYPE html>
            <html>
            <head>
                <style>
                    body { font-family: Arial, sans-serif; background-color: #f4f4f4; padding: 20px; }
                    .container { max-width: 600px; margin: 0 auto; background: white; border-radius: 10px; padding: 30px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
                    .header { text-align: center; margin-bottom: 30px; }
                    .header h2 { color: #333; margin: 0; }
                    .otp-box { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; text-align: center; padding: 20px; border-radius: 8px; margin: 20px 0; }
                    .otp-code { font-size: 48px; letter-spacing: 8px; font-weight: bold; font-family: 'Courier New', monospace; margin: 10px 0; }
                    .expiry { color: #ff6b6b; font-weight: bold; }
                    .footer { margin-top: 30px; padding-top: 20px; border-top: 1px solid #eee; text-align: center; color: #666; font-size: 14px; }
                    .warning { background: #fff3cd; border: 1px solid #ffeeba; color: #856404; padding: 10px; border-radius: 5px; margin: 20px 0; font-size: 14px; }
                </style>
            </head>
            <body>
                <div class='container'>
                    <div class='header'>
                        <h2>🔐 Login Verification</h2>
                        <p>Hello, " . htmlspecialchars($name) . "!</p>
                    </div>
                    
                    <p>You are trying to log in to the Library Management System. Use the verification code below to complete your login:</p>
                    
                    <div class='otp-box'>
                        <div style='font-size: 18px; margin-bottom: 10px;'>Your Verification Code</div>
                        <div class='otp-code'>" . $otp . "</div>
                        <div style='margin-top: 10px;'>This code will expire in <span class='expiry'>10 minutes</span></div>
                    </div>
                    
                    <div class='warning'>
                        ⚠️ If you didn't request this login, please ignore this email or contact the library administrator.
                    </div>
                    
                    <div class='footer'>
                        <p>This is an automated message from " . APP_NAME . " Library System.<br>
                        Please do not reply to this email.</p>
                        <p>© " . date('Y') . " " . APP_NAME . ". All rights reserved.</p>
                    </div>
                </div>
            </body>
            </html>
            ";
            
            // Plain text alternative
            $mail->AltBody = "Your login verification code is: {$otp}\n\nThis code will expire in 10 minutes.\n\nIf you didn't request this login, please ignore this email.";
            
            $mail->send();
            return true;
            
        } catch (Exception $e) {
            error_log("OTP Email Error: " . $mail->ErrorInfo);
            return false;
        }
    }
    
    /**
     * Verify OTP for user
     */
    public function verifyOTP($userId, $otp) {
        $stmt = $this->db->prepare("SELECT otp_code, otp_expires_at, otp_attempts FROM users WHERE id = ?");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 0) {
            return ['valid' => false, 'message' => 'User not found'];
        }
        
        $user = $result->fetch_assoc();
        
        // Check if OTP exists
        if (empty($user['otp_code'])) {
            return ['valid' => false, 'message' => 'No OTP code found. Please request a new one.'];
        }
        
        // Check if expired
        if (strtotime($user['otp_expires_at']) < time()) {
            return ['valid' => false, 'message' => 'OTP code has expired. Please request a new one.'];
        }
        
        // Check attempts (max 3 attempts)
        if ($user['otp_attempts'] >= 3) {
            return ['valid' => false, 'message' => 'Too many failed attempts. Please request a new OTP.'];
        }
        
        // Verify OTP
        if ($user['otp_code'] !== $otp) {
            // Increment attempts
            $newAttempts = $user['otp_attempts'] + 1;
            $stmt = $this->db->prepare("UPDATE users SET otp_attempts = ? WHERE id = ?");
            $stmt->bind_param('ii', $newAttempts, $userId);
            $stmt->execute();
            
            return ['valid' => false, 'message' => 'Invalid OTP code. Attempts remaining: ' . (3 - $newAttempts)];
        }
        
        // Clear OTP after successful verification
        $stmt = $this->db->prepare("UPDATE users SET otp_code = NULL, otp_expires_at = NULL, otp_attempts = 0 WHERE id = ?");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        
        return ['valid' => true, 'message' => 'OTP verified successfully'];
    }
    
    /**
     * Resend OTP to user
     */
    public function resendOTP($userId) {
        // Get user email
        $stmt = $this->db->prepare("SELECT email, name FROM users WHERE id = ?");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 0) {
            return ['success' => false, 'message' => 'User not found'];
        }
        
        $user = $result->fetch_assoc();
        
        // Send new OTP
        return $this->sendOTP($userId, $user['email'], $user['name']);
    }
}
?>