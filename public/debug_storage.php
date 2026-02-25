<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

$pdo = DB::conn();

echo "<h2>Storage Debug Info</h2>";

// Check if storage_requests table exists
try {
    $result = $pdo->query("SHOW TABLES LIKE 'storage_requests'");
    if ($result->rowCount() > 0) {
        echo "<p style='color:green'>✓ storage_requests table exists</p>";
        
        // Show table structure
        $stmt = $pdo->query("DESCRIBE storage_requests");
        echo "<h3>Table Structure:</h3>";
        echo "<table border='1' cellpadding='5'>";
        echo "<tr><th>Field</th><th>Type</th><th>Null</th><th>Key</th></tr>";
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            echo "<tr>";
            echo "<td>" . $row['Field'] . "</td>";
            echo "<td>" . $row['Type'] . "</td>";
            echo "<td>" . $row['Null'] . "</td>";
            echo "<td>" . $row['Key'] . "</td>";
            echo "</tr>";
        }
        echo "</table>";
        
        // Count existing requests
        $count = $pdo->query("SELECT COUNT(*) as total FROM storage_requests")->fetch(PDO::FETCH_ASSOC);
        echo "<p>Total requests in database: " . $count['total'] . "</p>";
        
    } else {
        echo "<p style='color:red'>✗ storage_requests table does NOT exist!</p>";
        echo "<p>You need to run the SQL migration on your domain database.</p>";
    }
} catch (Exception $e) {
    echo "<p style='color:red'>Error: " . $e->getMessage() . "</p>";
}

// Test database connection
try {
    $pdo->query("SELECT 1");
    echo "<p style='color:green'>✓ Database connection working</p>";
} catch (Exception $e) {
    echo "<p style='color:red'>✗ Database connection failed: " . $e->getMessage() . "</p>";
}

// Show PHP error logging status
echo "<h3>PHP Configuration:</h3>";
echo "<p>error_log: " . (ini_get('error_log') ?: 'Not set') . "</p>";
echo "<p>display_errors: " . (ini_get('display_errors') ? 'On' : 'Off') . "</p>";
echo "<p>log_errors: " . (ini_get('log_errors') ? 'On' : 'Off') . "</p>";