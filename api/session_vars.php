<?php
/**
 * Session Variables API
 * Handles setting and getting session variables for database triggers
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_login();

// Only staff roles can set session variables
if (!in_array(current_user()['role'], ['admin','librarian','assistant'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied']);
    exit;
}

$pdo = DB::conn();
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'POST':
        setSessionVar();
        break;
    case 'GET':
        getSessionVar();
        break;
    case 'DELETE':
        if (isset($_GET['clear_all'])) {
            clearAllSessionVars();
        } else {
            clearSessionVar();
        }
        break;
    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        break;
}

/**
 * Set a session variable in MySQL
 * This stores variables that can be accessed by database triggers
 */
function setSessionVar() {
    global $pdo;
    
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input || !isset($input['key']) || !isset($input['value'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing key or value']);
        return;
    }
    
    $key = preg_replace('/[^a-zA-Z0-9_]/', '', $input['key']);
    $value = $input['value'];
    
    // Sanitize and escape the value
    if (is_numeric($value)) {
        $escaped_value = $value;
    } else {
        $escaped_value = "'" . addslashes($value) . "'";
    }
    
    try {
        // Set the session variable in MySQL
        $stmt = $pdo->prepare("SET @{$key} = ?");
        $stmt->execute([$value]);
        $stmt->closeCursor();
        
        // Also store in PHP session for persistence across requests
        if (!isset($_SESSION['mysql_vars'])) {
            $_SESSION['mysql_vars'] = [];
        }
        $_SESSION['mysql_vars'][$key] = $value;
        
        echo json_encode([
            'success' => true,
            'key' => $key,
            'value' => $value
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to set session variable: ' . $e->getMessage()]);
    }
}

/**
 * Get a session variable value
 */
function getSessionVar() {
    global $pdo;
    
    $key = $_GET['key'] ?? '';
    $key = preg_replace('/[^a-zA-Z0-9_]/', '', $key);
    
    if (!$key) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing key']);
        return;
    }
    
    try {
        // Try to get from MySQL
        $stmt = $pdo->prepare("SELECT @{$key} as value");
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        
        $value = $result['value'] ?? null;
        
        // Fallback to PHP session
        if ($value === null && isset($_SESSION['mysql_vars'][$key])) {
            $value = $_SESSION['mysql_vars'][$key];
            
            // Restore to MySQL
            $restore_stmt = $pdo->prepare("SET @{$key} = ?");
            $restore_stmt->execute([$value]);
            $restore_stmt->closeCursor();
        }
        
        echo json_encode([
            'key' => $key,
            'value' => $value
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to get session variable: ' . $e->getMessage()]);
    }
}

/**
 * Clear a session variable
 */
function clearSessionVar() {
    global $pdo;
    
    $key = $_GET['key'] ?? '';
    $key = preg_replace('/[^a-zA-Z0-9_]/', '', $key);
    
    if (!$key) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing key']);
        return;
    }
    
    try {
        // Clear MySQL variable
        $stmt = $pdo->prepare("SET @{$key} = NULL");
        $stmt->execute();
        $stmt->closeCursor();
        
        // Clear from PHP session
        if (isset($_SESSION['mysql_vars'][$key])) {
            unset($_SESSION['mysql_vars'][$key]);
        }
        
        echo json_encode([
            'success' => true,
            'key' => $key
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to clear session variable: ' . $e->getMessage()]);
    }
}

/**
 * Clear all session variables
 */
function clearAllSessionVars() {
    global $pdo;
    
    try {
        // Clear from PHP session
        $_SESSION['mysql_vars'] = [];
        
        echo json_encode([
            'success' => true,
            'message' => 'All session variables cleared'
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to clear session variables: ' . $e->getMessage()]);
    }
}