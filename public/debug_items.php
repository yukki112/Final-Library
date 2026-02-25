<?php
// Debug page for items
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();

$pdo = DB::conn();

// Check if tables exist
$tablesExist = [
    'synced_items' => false,
    'item_damage_reports' => false,
    'item_sync_logs' => false
];

try {
    $stmt = $pdo->query("SHOW TABLES");
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    foreach (array_keys($tablesExist) as $table) {
        $tablesExist[$table] = in_array($table, $tables);
    }
} catch (PDOException $e) {
    $dbError = $e->getMessage();
}

// Get count of records
$counts = [];
if ($tablesExist['synced_items']) {
    $stmt = $pdo->query("SELECT COUNT(*) FROM synced_items");
    $counts['synced_items'] = $stmt->fetchColumn();
    
    // Get active vs archived
    $stmt = $pdo->query("SELECT is_active, COUNT(*) FROM synced_items GROUP BY is_active");
    $counts['synced_items_status'] = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

if ($tablesExist['item_sync_logs']) {
    $stmt = $pdo->query("SELECT COUNT(*) FROM item_sync_logs");
    $counts['sync_logs'] = $stmt->fetchColumn();
}

// Get sample data from synced_items
$sampleItems = [];
if ($tablesExist['synced_items'] && $counts['synced_items'] > 0) {
    $stmt = $pdo->query("SELECT * FROM synced_items LIMIT 5");
    $sampleItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Test API connection
define('ITEMS_API_URL', 'https://qcprotektado.com/api/items.php');
$apiTest = ['success' => false, 'message' => '', 'data' => null];

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, ITEMS_API_URL);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_HEADER, true);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$error = curl_error($ch);
curl_close($ch);

if ($error) {
    $apiTest['message'] = "CURL Error: " . $error;
} else {
    $headers = substr($response, 0, $headerSize);
    $body = substr($response, $headerSize);
    $data = json_decode($body, true);
    
    $apiTest = [
        'success' => $httpCode === 200,
        'http_code' => $httpCode,
        'headers' => $headers,
        'data' => $data,
        'raw_sample' => substr($body, 0, 500) . '...',
        'message' => $httpCode === 200 ? 'API connected successfully' : "HTTP Error: $httpCode"
    ];
}

include __DIR__ . '/_header.php';
?>

<div class="page-container">
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">Debug: Items System</h1>
                    <p class="page-subtitle">Diagnose issues with the items sync and display</p>
                </div>
                <div class="header-actions">
                    <a href="manage_items.php" class="btn-primary">Back to Items</a>
                </div>
            </div>
        </div>
    </div>

    <!-- Database Tables Status -->
    <div class="debug-section card">
        <div class="debug-header">
            <h3>Database Tables Status</h3>
        </div>
        <div class="debug-body">
            <table class="debug-table">
                <thead>
                    <tr>
                        <th>Table Name</th>
                        <th>Exists</th>
                        <th>Record Count</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tablesExist as $table => $exists): ?>
                    <tr>
                        <td><code><?php echo $table; ?></code></td>
                        <td>
                            <?php if ($exists): ?>
                                <span class="badge-success">✓ Yes</span>
                            <?php else: ?>
                                <span class="badge-error">✗ No</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($exists && isset($counts[$table])): ?>
                                <?php echo $counts[$table]; ?> records
                                <?php if ($table === 'synced_items' && isset($counts['synced_items_status'])): ?>
                                    <br>
                                    <small>
                                        Active: <?php echo $counts['synced_items_status'][1] ?? 0; ?>, 
                                        Archived: <?php echo $counts['synced_items_status'][0] ?? 0; ?>
                                    </small>
                                <?php endif; ?>
                            <?php elseif ($exists): ?>
                                0 records
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            
            <?php if (isset($dbError)): ?>
                <div class="alert alert-danger">
                    <strong>Database Error:</strong> <?php echo htmlspecialchars($dbError); ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- API Test -->
    <div class="debug-section card">
        <div class="debug-header">
            <h3>API Connection Test</h3>
            <code class="api-url"><?php echo ITEMS_API_URL; ?></code>
        </div>
        <div class="debug-body">
            <div class="api-status">
                <strong>Status:</strong> 
                <?php if ($apiTest['success']): ?>
                    <span class="badge-success">✓ Connected (HTTP <?php echo $apiTest['http_code']; ?>)</span>
                <?php else: ?>
                    <span class="badge-error">✗ Failed (HTTP <?php echo $apiTest['http_code'] ?? 'N/A'; ?>)</span>
                <?php endif; ?>
            </div>
            
            <?php if (!empty($apiTest['message'])): ?>
                <div class="api-message"><?php echo htmlspecialchars($apiTest['message']); ?></div>
            <?php endif; ?>
            
            <?php if ($apiTest['success'] && isset($apiTest['data'])): ?>
                <div class="api-data">
                    <h4>API Response Structure:</h4>
                    <pre><?php 
                        if (is_array($apiTest['data'])) {
                            echo htmlspecialchars(print_r($apiTest['data'], true));
                        } else {
                            echo htmlspecialchars($apiTest['raw_sample']);
                        }
                    ?></pre>
                    
                    <?php if (isset($apiTest['data']['data']) && is_array($apiTest['data']['data'])): ?>
                        <h4>First Item in API Response:</h4>
                        <pre><?php 
                            $firstItem = reset($apiTest['data']['data']);
                            echo htmlspecialchars(print_r($firstItem, true));
                        ?></pre>
                        
                        <h4>Available Keys in API Item:</h4>
                        <div class="key-list">
                            <?php 
                            if (is_array($firstItem)) {
                                foreach (array_keys($firstItem) as $key) {
                                    echo '<span class="key-badge">' . htmlspecialchars($key) . '</span>';
                                }
                            }
                            ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Sample Data from Database -->
    <div class="debug-section card">
        <div class="debug-header">
            <h3>Sample Database Records</h3>
            <?php if ($tablesExist['synced_items']): ?>
                <span class="record-count">Showing up to 5 of <?php echo $counts['synced_items'] ?? 0; ?> records</span>
            <?php endif; ?>
        </div>
        <div class="debug-body">
            <?php if (empty($sampleItems)): ?>
                <div class="alert alert-info">
                    No records found in synced_items table. 
                    <a href="?action=sync&sync=now" class="btn-link">Click here to sync now</a>
                </div>
            <?php else: ?>
                <?php foreach ($sampleItems as $index => $item): ?>
                    <div class="sample-item">
                        <h4>Item #<?php echo $index + 1; ?> (ID: <?php echo $item['id']; ?>)</h4>
                        
                        <table class="key-value-table">
                            <?php foreach ($item as $key => $value): ?>
                                <tr>
                                    <th><code><?php echo $key; ?></code></th>
                                    <td>
                                        <?php 
                                        if (is_null($value)) {
                                            echo '<span class="null-value">NULL</span>';
                                        } elseif (empty($value) && $value !== 0 && $value !== '0') {
                                            echo '<span class="empty-value">EMPTY</span>';
                                        } else {
                                            echo htmlspecialchars(var_export($value, true));
                                        }
                                        ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Fix Recommendations -->
    <div class="debug-section card">
        <div class="debug-header">
            <h3>Diagnosis & Fixes</h3>
        </div>
        <div class="debug-body">
            <?php
            $issues = [];
            
            // Check if tables exist
            if (!$tablesExist['synced_items']) {
                $issues[] = [
                    'type' => 'error',
                    'title' => 'Missing Table: synced_items',
                    'fix' => 'Run the SQL create table command for synced_items'
                ];
            }
            
            // Check if there are any records
            if ($tablesExist['synced_items'] && ($counts['synced_items'] ?? 0) === 0) {
                $issues[] = [
                    'type' => 'warning',
                    'title' => 'No Items in Database',
                    'fix' => 'Click the "Sync Now" button to fetch items from the API'
                ];
            }
            
            // Check API connection
            if (!$apiTest['success']) {
                $issues[] = [
                    'type' => 'error',
                    'title' => 'API Connection Failed',
                    'fix' => 'Check if the API endpoint is accessible. You may need to configure CORS or check network settings.'
                ];
            }
            
            // Check data structure
            if ($tablesExist['synced_items'] && !empty($sampleItems)) {
                $firstItem = $sampleItems[0];
                $requiredKeys = ['item_code', 'item_name', 'status', 'condition'];
                $missingKeys = [];
                
                foreach ($requiredKeys as $key) {
                    if (!array_key_exists($key, $firstItem)) {
                        $missingKeys[] = $key;
                    }
                }
                
                if (!empty($missingKeys)) {
                    $issues[] = [
                        'type' => 'warning',
                        'title' => 'Missing Expected Columns',
                        'fix' => 'The table is missing these columns: ' . implode(', ', $missingKeys) . '. Run the ALTER TABLE commands below.'
                    ];
                }
            }
            
            if (empty($issues)): ?>
                <div class="alert alert-success">
                    <strong>✓ All systems look good!</strong> The items system appears to be properly configured.
                </div>
            <?php else: ?>
                <?php foreach ($issues as $issue): ?>
                    <div class="issue-item issue-<?php echo $issue['type']; ?>">
                        <h4><?php echo $issue['title']; ?></h4>
                        <p><strong>Fix:</strong> <?php echo $issue['fix']; ?></p>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- SQL Fixes -->
    <div class="debug-section card">
        <div class="debug-header">
            <h3>SQL Fix Commands</h3>
        </div>
        <div class="debug-body">
            <h4>If table exists but columns are missing:</h4>
            <pre class="sql-code">
ALTER TABLE synced_items 
ADD COLUMN IF NOT EXISTS `item_code` varchar(64) AFTER `remote_id`,
ADD COLUMN IF NOT EXISTS `item_name` varchar(255) AFTER `item_code`,
ADD COLUMN IF NOT EXISTS `status` varchar(50) DEFAULT 'available' AFTER `notes`,
ADD COLUMN IF NOT EXISTS `condition` varchar(50) DEFAULT 'good' AFTER `current_value`;</pre>

            <h4>To see actual table structure:</h4>
            <pre class="sql-code">DESCRIBE synced_items;</pre>
            
            <h4>To check what's in your table right now:</h4>
            <pre class="sql-code">SELECT id, remote_id, item_code, item_name, status, `condition` FROM synced_items LIMIT 10;</pre>
            
            <h4>To run these commands:</h4>
            <ol>
                <li>Open phpMyAdmin</li>
                <li>Select your database (<code>libraryyy</code>)</li>
                <li>Click on the "SQL" tab</li>
                <li>Paste and run the commands above</li>
            </ol>
        </div>
    </div>

    <!-- Quick Actions -->
    <div class="debug-section card">
        <div class="debug-header">
            <h3>Quick Actions</h3>
        </div>
        <div class="debug-body">
            <div class="action-buttons">
                <a href="?action=sync&sync=now" class="btn-primary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M23 4v6h-6"/>
                        <path d="M1 20v-6h6"/>
                        <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
                    </svg>
                    Run Sync Now
                </a>
                <a href="manage_items.php" class="btn-secondary">View Items Page</a>
                <a href="?fix=create_tables" class="btn-warning" onclick="return confirm('This will attempt to create missing tables. Continue?')">
                    Create Missing Tables
                </a>
            </div>
        </div>
    </div>
</div>

<style>
.debug-section {
    margin-bottom: 30px;
}

.debug-header {
    padding: 16px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.debug-header h3 {
    margin: 0;
    font-size: 1.125rem;
    color: var(--gray-800);
}

.debug-body {
    padding: 24px;
}

.debug-table {
    width: 100%;
    border-collapse: collapse;
}

.debug-table th {
    text-align: left;
    padding: 10px;
    background: var(--gray-100);
    font-weight: 600;
}

.debug-table td {
    padding: 10px;
    border-bottom: 1px solid var(--gray-200);
}

.badge-success {
    background: #d1fae5;
    color: #065f46;
    padding: 4px 10px;
    border-radius: 16px;
    font-size: 0.875rem;
    font-weight: 600;
}

.badge-error {
    background: #fee2e2;
    color: #991b1b;
    padding: 4px 10px;
    border-radius: 16px;
    font-size: 0.875rem;
    font-weight: 600;
}

.api-url {
    background: var(--gray-200);
    padding: 6px 12px;
    border-radius: var(--radius);
    font-size: 0.875rem;
}

.api-status {
    margin-bottom: 16px;
}

.api-message {
    padding: 12px;
    background: var(--gray-100);
    border-radius: var(--radius);
    margin-bottom: 16px;
}

.api-data {
    background: var(--gray-50);
    padding: 16px;
    border-radius: var(--radius);
    border: 1px solid var(--gray-200);
}

.api-data pre {
    background: #1e1e1e;
    color: #d4d4d4;
    padding: 12px;
    border-radius: var(--radius);
    overflow-x: auto;
    font-size: 0.875rem;
    max-height: 300px;
}

.key-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 8px;
}

.key-badge {
    background: var(--primary-light);
    color: var(--primary-dark);
    padding: 4px 10px;
    border-radius: 16px;
    font-size: 0.875rem;
    font-family: monospace;
}

.sample-item {
    margin-bottom: 24px;
    padding-bottom: 24px;
    border-bottom: 1px solid var(--gray-200);
}

.sample-item:last-child {
    border-bottom: none;
    margin-bottom: 0;
    padding-bottom: 0;
}

.sample-item h4 {
    margin: 0 0 12px 0;
    color: var(--gray-700);
}

.key-value-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.875rem;
}

.key-value-table th {
    text-align: left;
    padding: 8px;
    background: var(--gray-100);
    width: 200px;
    font-family: monospace;
}

.key-value-table td {
    padding: 8px;
    border-bottom: 1px solid var(--gray-200);
}

.null-value {
    color: #ef4444;
    font-weight: 600;
}

.empty-value {
    color: #f59e0b;
    font-weight: 600;
}

.issue-item {
    padding: 16px;
    border-radius: var(--radius);
    margin-bottom: 12px;
}

.issue-item:last-child {
    margin-bottom: 0;
}

.issue-error {
    background: #fee2e2;
    border: 1px solid #fecaca;
}

.issue-warning {
    background: #fef3c7;
    border: 1px solid #fde68a;
}

.issue-item h4 {
    margin: 0 0 8px 0;
    color: var(--gray-800);
}

.sql-code {
    background: #1e1e1e;
    color: #d4d4d4;
    padding: 16px;
    border-radius: var(--radius);
    overflow-x: auto;
    font-family: monospace;
    margin: 8px 0 16px;
}

.action-buttons {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
}

.btn-warning {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: #f59e0b;
    color: white;
    border-radius: var(--radius);
    text-decoration: none;
    font-weight: 600;
}

.btn-warning:hover {
    background: #d97706;
    color: white;
    text-decoration: none;
}

.btn-link {
    color: var(--primary);
    text-decoration: underline;
    margin-left: 8px;
}

.alert-info {
    background: #e0f2fe;
    color: #0369a1;
    padding: 12px 16px;
    border-radius: var(--radius);
    border: 1px solid #bae6fd;
}
</style>

<?php include __DIR__ . '/_footer.php'; ?>