<?php
// check_config.php - Diagnostic script
error_reporting(E_ALL);
ini_set('display_errors', 1);

echo "<h1>Server Configuration Check</h1>";

// Check file permissions
$upload_dir = '../uploads/ebooks/';
echo "<h2>Upload Directory</h2>";
echo "Path: " . realpath($upload_dir) . "<br>";
echo "Exists: " . (file_exists($upload_dir) ? "Yes" : "No") . "<br>";
echo "Writable: " . (is_writable($upload_dir) ? "Yes" : "No") . "<br>";

// Check PDF file
$test_file = '697f5c2d52ced_Introduction_To_Computer_Science_-_WEB_compressed.pdf';
$test_path = $upload_dir . $test_file;
echo "<h2>Test PDF File</h2>";
echo "Path: " . $test_path . "<br>";
echo "Exists: " . (file_exists($test_path) ? "Yes" : "No") . "<br>";
echo "Readable: " . (is_readable($test_path) ? "Yes" : "No") . "<br>";

// Check MIME type
if (file_exists($test_path)) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime_type = finfo_file($finfo, $test_path);
    finfo_close($finfo);
    echo "MIME Type: " . $mime_type . "<br>";
}

// Check PHP configuration
echo "<h2>PHP Configuration</h2>";
echo "PHP Version: " . phpversion() . "<br>";
echo "Memory Limit: " . ini_get('memory_limit') . "<br>";
echo "Upload Max Filesize: " . ini_get('upload_max_filesize') . "<br>";
echo "Post Max Size: " . ini_get('post_max_size') . "<br>";
echo "File Uploads: " . ini_get('file_uploads') . "<br>";

// Check if PDF extensions are installed
echo "<h2>PDF Support</h2>";
if (extension_loaded('fileinfo')) {
    echo "Fileinfo extension: Enabled<br>";
} else {
    echo "Fileinfo extension: Not enabled - Required for MIME type detection<br>";
}

// Test file reading
if (file_exists($test_path)) {
    echo "<h2>File Read Test</h2>";
    $file_size = filesize($test_path);
    echo "File Size: " . $file_size . " bytes<br>";
    
    // Read first 100 bytes to check if it's actually a PDF
    $handle = fopen($test_path, 'rb');
    if ($handle) {
        $header = fread($handle, 100);
        fclose($handle);
        echo "First 100 bytes: " . htmlspecialchars(bin2hex($header)) . "<br>";
        if (strpos($header, '%PDF') !== false) {
            echo "✓ PDF signature found (valid PDF)<br>";
        } else {
            echo "✗ PDF signature NOT found (invalid/corrupted PDF)<br>";
        }
    }
}
?>