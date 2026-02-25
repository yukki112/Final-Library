<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';

start_app_session();

// Check if this is a timeout logout
$timeout = isset($_GET['timeout']);

// Clear any session messages
if ($timeout) {
    $_SESSION['logout_message'] = 'Your session has expired due to inactivity. Please login again.';
} else {
    $_SESSION['logout_message'] = 'You have been successfully logged out.';
}

// Perform logout
logout_user();

// Redirect to login page with message
// Hardcode the correct URL without LMS=PHP
$redirect_url = 'https://libray.bcp-sms2.com/public/login.php';
if ($timeout) {
    $redirect_url .= '?timeout=1';
}

header('Location: ' . $redirect_url);
exit;