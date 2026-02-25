<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';

start_app_session();
if (is_logged_in()) {
    header('Location: ' . APP_BASE_URL . '/dashboard.php');
    exit;
}

// Get lockout status if exists
$lockout_until = null;
$attempts_remaining = 3;
if (isset($_SESSION['login_attempts']) && isset($_SESSION['login_lockout_until'])) {
    if (time() < $_SESSION['login_lockout_until']) {
        $lockout_until = $_SESSION['login_lockout_until'];
        $minutes_remaining = ceil(($lockout_until - time()) / 60);
    } else {
        // Clear expired lockout
        unset($_SESSION['login_attempts']);
        unset($_SESSION['login_lockout_until']);
    }
}
if (isset($_SESSION['login_attempts'])) {
    $attempts_remaining = max(0, 3 - $_SESSION['login_attempts']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Login - <?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="stylesheet" href="styles/main.css" />
    <style>
        /* Original styles - exactly as you had them */
        .login-form {
            animation: fadeInUp 0.6s ease-out;
        }
        
        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .form-group input::placeholder {
            color: #9ca3af;
            transition: color 0.3s ease;
        }
        
        .form-group input:focus::placeholder {
            color: #6b7280;
        }
        
        .password-hint {
            font-size: 12px;
            color: #6b7280;
            margin-top: 4px;
            display: block;
        }
        
        .loading {
            display: inline-block;
            width: 20px;
            height: 20px;
            border: 2px solid #fff;
            border-radius: 50%;
            border-top-color: transparent;
            animation: spin 1s linear infinite;
            margin-right: 8px;
            vertical-align: middle;
        }
        
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        
        .login-info {
            background-color: #f0f9ff;
            border-left: 4px solid #3b82f6;
            padding: 12px;
            margin: 16px 0;
            border-radius: 4px;
            font-size: 14px;
            color: #1e40af;
        }
        
        .lockout-message {
            background-color: #fee2e2;
            border-left: 4px solid #ef4444;
            padding: 12px;
            margin: 16px 0;
            border-radius: 4px;
            font-size: 14px;
            color: #991b1b;
        }
        
        .attempts-counter {
            text-align: right;
            font-size: 12px;
            color: #6b7280;
            margin-top: 4px;
        }
        
        /* Modal styles - added without changing original design */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-color: rgba(0, 0, 0, 0.5);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            backdrop-filter: blur(4px);
        }
        
        .modal-overlay.active {
            display: flex;
        }
        
        .modal-content {
            background: white;
            border-radius: 8px;
            padding: 32px;
            width: 90%;
            max-width: 400px;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
            animation: modalFadeIn 0.3s ease-out;
        }
        
        @keyframes modalFadeIn {
            from {
                opacity: 0;
                transform: translateY(-20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .modal-header {
            text-align: center;
            margin-bottom: 24px;
        }
        
        .modal-header h2 {
            color: #333;
            font-size: 24px;
            margin-bottom: 8px;
        }
        
        .modal-header p {
            color: #666;
            font-size: 14px;
        }
        
        .modal-close {
            position: absolute;
            top: 16px;
            right: 16px;
            background: none;
            border: none;
            font-size: 24px;
            cursor: pointer;
            color: #999;
            width: 32px;
            height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
        }
        
        .modal-close:hover {
            background-color: #f3f4f6;
            color: #333;
        }
        
        .email-mask {
            background-color: #f3f4f6;
            padding: 8px 16px;
            border-radius: 4px;
            font-weight: 500;
            color: #3b82f6;
            display: inline-block;
            margin-top: 8px;
        }
        
        .otp-input {
            margin: 24px 0;
        }
        
        .otp-input input {
            width: 100%;
            padding: 12px 16px;
            font-size: 24px;
            letter-spacing: 8px;
            text-align: center;
            border: 2px solid #e0e0e0;
            border-radius: 8px;
            font-family: monospace;
            text-transform: uppercase;
        }
        
        .otp-input input:focus {
            border-color: #3b82f6;
            outline: none;
        }
        
        .otp-timer {
            text-align: center;
            font-size: 14px;
            color: #666;
            margin-bottom: 16px;
        }
        
        .timer-display {
            font-weight: 600;
            color: #ef4444;
        }
        
        .otp-error {
            color: #ef4444;
            font-size: 14px;
            text-align: center;
            margin: 8px 0;
            display: none;
        }
        
        .otp-error.show {
            display: block;
        }
        
        .resend-link {
            text-align: center;
            margin-top: 16px;
        }
        
        .resend-link a {
            color: #3b82f6;
            text-decoration: none;
            font-size: 14px;
            cursor: pointer;
        }
        
        .resend-link a:hover {
            text-decoration: underline;
        }
        
        .resend-link a.disabled {
            color: #999;
            cursor: not-allowed;
            pointer-events: none;
        }
        
        .back-link {
            text-align: center;
            margin-top: 16px;
        }
        
        .back-link a {
            color: #6b7280;
            text-decoration: none;
            font-size: 13px;
        }
        
        .back-link a:hover {
            color: #333;
        }
    </style>
</head>
<body class="login-container">
    <!-- Original login form - exactly as you had it, with remember me removed -->
    <form class="login-card login-form" onsubmit="return false;">
        <div class="login-header">
            <div class="login-icon">
                <img src="<?= htmlspecialchars(APP_LOGO_URL) ?>" alt="logo" onerror="this.style.display='none'" />
            </div>
            <h1><?= htmlspecialchars(APP_NAME) ?></h1>
            <p class="login-subtitle">Library Management System</p>
        </div>

        <div id="error" class="login-error"></div>
        
        <?php if ($lockout_until): ?>
            <div class="lockout-message">
                <strong>Account temporarily locked</strong><br>
                Too many failed login attempts. Please try again in <?= $minutes_remaining ?> minute(s).
            </div>
        <?php endif; ?>

        <div class="form-group">
            <label for="username">Username / Library ID</label>
            <input id="username" autocomplete="username" required placeholder="Enter username or library ID" 
                   <?= $lockout_until ? 'disabled' : '' ?> />
        </div>
        
        <div class="form-group">
            <label for="password">Password</label>
            <div class="password-field">
                <input id="password" type="password" autocomplete="current-password" required placeholder="Enter your password" 
                       <?= $lockout_until ? 'disabled' : '' ?> />
                <button type="button" class="toggle-eye" aria-label="Toggle password" onclick="togglePassword('password', this)" title="Show/Hide">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                </button>
            </div>
        </div>


        <button class="btn btn-primary btn-full" type="button" onclick="handleLogin()" id="loginBtn" <?= $lockout_until ? 'disabled' : '' ?>>
            <span id="btnText">Sign In</span>
            <span id="btnLoader" style="display:none;" class="loading"></span>
        </button>
    </form>

    <!-- OTP Modal - new but matches the design -->
    <div id="otpModal" class="modal-overlay">
        <div class="modal-content">
            <button class="modal-close" onclick="closeOTPModal()">&times;</button>
            
            <div class="modal-header">
                <h2>Verify Your Identity</h2>
                <p>We've sent a verification code to:</p>
                <div class="email-mask" id="maskedEmail">your-email@domain.com</div>
            </div>
            
            <div class="otp-input">
                <input 
                    type="text" 
                    id="otpCode" 
                    placeholder="ENTER THE CODE" 
                    maxlength="6" 
                    oninput="this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '')"
                    autocomplete="off"
                />
            </div>
            
            <div class="otp-timer">
                Code expires in <span class="timer-display" id="timerDisplay">05:00</span>
            </div>
            
            <div id="otpError" class="otp-error"></div>
            
            <button class="btn btn-primary btn-full" type="button" onclick="verifyOTP()" id="verifyBtn">
                <span id="verifyText">Verify & Continue</span>
                <span id="verifyLoader" style="display:none;" class="loading"></span>
            </button>
            
            <div class="resend-link">
                <a onclick="resendOTP()" id="resendLink">Didn't receive code? Resend</a>
            </div>
            
            <div class="back-link">
                <a href="#" onclick="closeOTPModal(); return false;">Use different account</a>
            </div>
        </div>
    </div>

    <script>
        let pendingUserId = null;
        let otpTimer = null;
        let timeLeft = 300; // 5 minutes (changed from 600)
        let resendCooldown = 0;
        
        async function handleLogin() {
            const username = document.getElementById('username').value.trim();
            const password = document.getElementById('password').value;
            const err = document.getElementById('error');
            const loginBtn = document.getElementById('loginBtn');
            const btnText = document.getElementById('btnText');
            const btnLoader = document.getElementById('btnLoader');
            
            err.style.display = 'none';
            
            if (!username || !password) {
                showError('Please enter both username and password');
                return;
            }
            
            // Show loading
            btnText.style.display = 'none';
            btnLoader.style.display = 'inline-block';
            loginBtn.disabled = true;
            
            try {
                const loginResponse = await fetch('../api/auth.php?action=login', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ username, password })
                });
                
                const loginData = await loginResponse.json();
                
                if (loginData.status === 'otp_required') {
                    pendingUserId = loginData.user_id;
                    showOTPModal(loginData.email || 'your email');
                    
                    // Reset attempts counter on successful login step
                    await fetch('../api/auth.php?action=reset_attempts', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' }
                    });
                    
                    return;
                }
                
                if (loginResponse.ok) {
                    handleSuccessfulLogin(loginData);
                    return;
                }
                
                // Handle failed login
                if (loginData.attempts_remaining !== undefined) {
                    document.getElementById('attemptsRemaining').textContent = loginData.attempts_remaining;
                    
                    if (loginData.lockout_minutes) {
                        showError(`Too many failed attempts. Account locked for ${loginData.lockout_minutes} minutes.`);
                        setTimeout(() => window.location.reload(), 3000);
                    } else {
                        showError(loginData.error || 'Invalid username or password');
                    }
                } else {
                    await tryStudentLogin(username, password);
                }
                
            } catch (error) {
                showError('Login failed: ' + error.message);
            } finally {
                btnText.style.display = 'inline';
                btnLoader.style.display = 'none';
                loginBtn.disabled = false;
            }
        }
        
        async function tryStudentLogin(username, password) {
            if (!/^\d+$/.test(username)) {
                showError('Invalid username or password');
                return;
            }
            
            let studentData = null;
            
            try {
                const apiResponse = await fetch('https://ttm.qcprotektado.com/api/students.php');
                if (apiResponse.ok) {
                    const apiData = await apiResponse.json();
                    if (apiData.records) {
                        studentData = apiData.records.find(s => s.student_id == username);
                    }
                }
            } catch (apiError) {
                console.log('External API not available');
            }
            
            if (studentData) {
                const syncResponse = await fetch('../api/auth.php?action=sync_student', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ 
                        student_id: username,
                        student_data: studentData
                    })
                });
                
                const syncData = await syncResponse.json();
                
                if (!syncResponse.ok) {
                    showError(syncData.error || 'Failed to sync student account');
                    return;
                }
            }
            
            const retryResponse = await fetch('../api/auth.php?action=login', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ username, password: password || '0000' })
            });
            
            const retryData = await retryResponse.json();
            
            if (retryData.status === 'otp_required') {
                pendingUserId = retryData.user_id;
                showOTPModal(retryData.email || 'your email');
                
                // Reset attempts counter on successful login step
                await fetch('../api/auth.php?action=reset_attempts', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' }
                });
                
                return;
            }
            
            if (!retryResponse.ok) {
                if (retryData.attempts_remaining !== undefined) {
                    document.getElementById('attemptsRemaining').textContent = retryData.attempts_remaining;
                    
                    if (retryData.lockout_minutes) {
                        showError(`Too many failed attempts. Account locked for ${retryData.lockout_minutes} minutes.`);
                        setTimeout(() => window.location.reload(), 3000);
                    } else {
                        showError(retryData.error || 'Login failed. Please check your credentials.');
                    }
                } else {
                    showError(retryData.error || 'Login failed. Please check your credentials.');
                }
                return;
            }
            
            handleSuccessfulLogin(retryData);
        }
        
        function showOTPModal(email) {
            document.getElementById('maskedEmail').textContent = email;
            
            const modal = document.getElementById('otpModal');
            modal.classList.add('active');
            
            setTimeout(() => {
                document.getElementById('otpCode').focus();
            }, 100);
            
            timeLeft = 300; // 5 minutes (changed from 600)
            updateTimerDisplay();
            
            if (otpTimer) clearInterval(otpTimer);
            otpTimer = setInterval(() => {
                timeLeft--;
                updateTimerDisplay();
                
                if (timeLeft <= 0) {
                    clearInterval(otpTimer);
                    document.getElementById('timerDisplay').textContent = 'Expired';
                    showOTPError('Code expired. Please request a new one.');
                    
                    // Auto-close modal after expiration
                    setTimeout(() => {
                        closeOTPModal();
                    }, 3000);
                }
            }, 1000);
        }
        
        function closeOTPModal() {
            const modal = document.getElementById('otpModal');
            modal.classList.remove('active');
            document.getElementById('otpCode').value = '';
            document.getElementById('otpError').classList.remove('show');
            
            if (otpTimer) {
                clearInterval(otpTimer);
                otpTimer = null;
            }
        }
        
        function updateTimerDisplay() {
            const minutes = Math.floor(timeLeft / 60);
            const seconds = timeLeft % 60;
            document.getElementById('timerDisplay').textContent = 
                `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
        }
        
        async function verifyOTP() {
            const otpCode = document.getElementById('otpCode').value.trim();
            const verifyBtn = document.getElementById('verifyBtn');
            const verifyText = document.getElementById('verifyText');
            const verifyLoader = document.getElementById('verifyLoader');
            
            if (!otpCode || otpCode.length !== 6) {
                showOTPError('Please enter a valid 6-character code');
                return;
            }
            
            verifyText.style.display = 'none';
            verifyLoader.style.display = 'inline-block';
            verifyBtn.disabled = true;
            
            try {
                const response = await fetch('../api/auth.php?action=verify_otp', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ 
                        otp_code: otpCode, 
                        user_id: pendingUserId
                    })
                });
                
                const data = await response.json();
                
                if (!response.ok) {
                    if (data.attempts_remaining !== undefined) {
                        throw new Error(`Invalid code. ${data.attempts_remaining} attempts remaining.`);
                    }
                    throw new Error(data.error || 'OTP verification failed');
                }
                
                if (otpTimer) {
                    clearInterval(otpTimer);
                }
                
                handleSuccessfulLogin(data);
                
            } catch (error) {
                showOTPError(error.message);
            } finally {
                verifyText.style.display = 'inline';
                verifyLoader.style.display = 'none';
                verifyBtn.disabled = false;
            }
        }
        
        async function resendOTP() {
            const resendLink = document.getElementById('resendLink');
            
            if (resendCooldown > 0) {
                showOTPError(`Please wait ${resendCooldown} seconds`);
                return;
            }
            
            resendLink.classList.add('disabled');
            resendLink.textContent = 'Sending...';
            
            try {
                const response = await fetch('../api/auth.php?action=resend_otp', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ user_id: pendingUserId })
                });
                
                const data = await response.json();
                
                if (!response.ok) {
                    if (data.wait_seconds) {
                        resendCooldown = data.wait_seconds;
                        startResendCooldown();
                        throw new Error(`Please wait ${data.wait_seconds} seconds`);
                    }
                    throw new Error(data.error || 'Failed to resend code');
                }
                
                timeLeft = 300; // Reset to 5 minutes (changed from 600)
                updateTimerDisplay();
                
                if (data.email) {
                    document.getElementById('maskedEmail').textContent = data.email;
                }
                
                showOTPSuccess('New code sent!');
                
            } catch (error) {
                showOTPError(error.message);
            } finally {
                resendLink.classList.remove('disabled');
                resendLink.textContent = 'Didn\'t receive code? Resend';
            }
        }
        
        function startResendCooldown() {
            const interval = setInterval(() => {
                resendCooldown--;
                if (resendCooldown <= 0) {
                    clearInterval(interval);
                }
            }, 1000);
        }
        
        function handleSuccessfulLogin(data) {
            if (data.csrf) {
                sessionStorage.setItem('csrf', data.csrf);
            }
            window.location.href = 'dashboard.php';
        }
        
        function showError(message) {
            const err = document.getElementById('error');
            err.textContent = message;
            err.style.display = 'block';
            err.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        
        function showOTPError(message) {
            const err = document.getElementById('otpError');
            err.textContent = message;
            err.classList.add('show');
        }
        
        function showOTPSuccess(message) {
            const err = document.getElementById('otpError');
            err.textContent = message;
            err.style.color = '#10b981';
            err.classList.add('show');
            
            setTimeout(() => {
                err.classList.remove('show');
                err.style.color = '';
            }, 3000);
        }
        
        function togglePassword(id, btn){
            const el = document.getElementById(id);
            const show = el.type === 'password';
            el.type = show ? 'text' : 'password';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.style.transform = show ? 'translateY(-50%) scale(1.2)' : 'translateY(-50%) scale(1)';
            setTimeout(() => {
                btn.style.transform = 'translateY(-50%)';
            }, 200);
        }
        
        window.addEventListener('DOMContentLoaded', () => {
            document.getElementById('username').addEventListener('keypress', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    document.getElementById('password').focus();
                }
            });
            
            document.getElementById('password').addEventListener('keypress', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    handleLogin();
                }
            });
            
            document.getElementById('otpCode').addEventListener('keypress', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    verifyOTP();
                }
            });
            
            document.getElementById('username').focus();
            
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    const modal = document.getElementById('otpModal');
                    if (modal.classList.contains('active')) {
                        closeOTPModal();
                    }
                }
            });
        });
    </script>
</body>
</html>