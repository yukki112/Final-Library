<?php
// import_items.php - Import items from storage
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();

$pdo = DB::conn();

// Generate CSRF token
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$csrf_token = $_SESSION['csrf_token'] ?? '';
if (empty($csrf_token)) {
    $csrf_token = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $csrf_token;
}

// Get storage items that are not yet imported
$sql = "SELECT * FROM storage_items WHERE imported = 0 ORDER BY sync_date DESC";
$stmt = $pdo->query($sql);
$storage_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Handle import
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_selected'])) {
    $selected_ids = $_POST['selected_items'] ?? [];
    
    if (!empty($selected_ids)) {
        $imported = 0;
        $errors = 0;
        
        foreach ($selected_ids as $storage_id) {
            try {
                // Get storage item
                $getStmt = $pdo->prepare("SELECT * FROM storage_items WHERE id = ?");
                $getStmt->execute([$storage_id]);
                $storage_item = $getStmt->fetch();
                
                if (!$storage_item) continue;
                
                // Insert into library_items
                $insertStmt = $pdo->prepare("
                    INSERT INTO library_items (
                        item_code, item_name, item_type, category_id, description,
                        brand, model, serial_number, purchase_date, purchase_price,
                        current_value, `condition`, location_section, location_room,
                        location_details, status, quantity, available_quantity,
                        notes, created_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()
                    )
                ");
                
                $current_value = $storage_item['current_value'] ?? $storage_item['purchase_price'] ?? 0;
                
                $insertStmt->execute([
                    $storage_item['item_code'],
                    $storage_item['item_name'],
                    $storage_item['item_type'] ?? 'furniture',
                    $storage_item['category_id'],
                    $storage_item['description'],
                    $storage_item['brand'],
                    $storage_item['model'],
                    $storage_item['serial_number'],
                    $storage_item['purchase_date'],
                    $storage_item['purchase_price'] ?? 0,
                    $current_value,
                    $storage_item['condition'] ?? 'good',
                    $storage_item['location_section'],
                    $storage_item['location_room'],
                    $storage_item['location_details'],
                    $storage_item['status'] ?? 'available',
                    $storage_item['quantity'] ?? 1,
                    $storage_item['available_quantity'] ?? 1,
                    "Imported from storage. Sync ID: " . $storage_item['sync_id']
                ]);
                
                $new_id = $pdo->lastInsertId();
                
                // Mark as imported
                $updateStmt = $pdo->prepare("UPDATE storage_items SET imported = 1, imported_at = NOW(), import_notes = ? WHERE id = ?");
                $updateStmt->execute(["Imported to main inventory with ID: " . $new_id, $storage_id]);
                
                $imported++;
                
                // Log action
                $logStmt = $pdo->prepare("INSERT INTO audit_logs (user_id, action, entity, entity_id, details) VALUES (?, 'import', 'library_items', ?, ?)");
                $logStmt->execute([
                    $_SESSION['user_id'],
                    $new_id,
                    json_encode(['storage_id' => $storage_id, 'item_code' => $storage_item['item_code']])
                ]);
                
            } catch (Exception $e) {
                $errors++;
            }
        }
        
        $message = "Successfully imported $imported items.";
        if ($errors > 0) $message .= " Failed to import $errors items.";
        
        // Refresh the list
        $stmt = $pdo->query("SELECT * FROM storage_items WHERE imported = 0 ORDER BY sync_date DESC");
        $storage_items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

include __DIR__ . '/_header.php';
?>

<div class="page-container">
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">Import Items from Storage</h1>
                    <p class="page-subtitle">Select items to import into the main library inventory</p>
                </div>
                <div class="header-actions">
                    <a href="manage_items.php" class="btn-secondary">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M19 12H5M12 19l-7-7 7-7"/>
                        </svg>
                        Back to Items
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="request-container">
        <div class="results-section card">
            <div class="results-header">
                <h3>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                        <polyline points="7 10 12 15 17 10"/>
                        <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                    Available Storage Items
                    <span class="results-count"><?php echo count($storage_items); ?> items ready to import</span>
                </h3>
            </div>

            <?php if (isset($message)): ?>
                <div class="alert alert-success"><?php echo htmlspecialchars($message); ?></div>
            <?php endif; ?>

            <?php if (empty($storage_items)): ?>
                <div class="empty-state">
                    <div class="empty-icon">
                        <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="2" y="7" width="20" height="15" rx="2" ry="2"/>
                            <polyline points="16 2 16 7 8 7 8 2"/>
                            <line x1="9" y1="15" x2="15" y2="15"/>
                        </svg>
                    </div>
                    <h3>No Items to Import</h3>
                    <p>All storage items have been imported or there are no items in storage.</p>
                    <a href="manage_items.php" class="btn-primary">Go to Items Management</a>
                </div>
            <?php else: ?>
                <form method="POST" onsubmit="return confirm('Import selected items?')">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    
                    <div class="import-tools">
                        <button type="button" class="btn-secondary" onclick="selectAll()">Select All</button>
                        <button type="button" class="btn-secondary" onclick="deselectAll()">Deselect All</button>
                        <button type="submit" name="import_selected" class="btn-primary">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                <polyline points="7 10 12 15 17 10"/>
                                <line x1="12" y1="15" x2="12" y2="3"/>
                            </svg>
                            Import Selected Items
                        </button>
                    </div>

                    <div class="import-table">
                        <table>
                            <thead>
                                <tr>
                                    <th width="40"><input type="checkbox" id="selectAllCheckbox" onclick="toggleAll(this)"></th>
                                    <th>Item Code</th>
                                    <th>Item Name</th>
                                    <th>Type</th>
                                    <th>Brand/Model</th>
                                    <th>Location</th>
                                    <th>Quantity</th>
                                    <th>Sync Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($storage_items as $item): ?>
                                <tr>
                                    <td><input type="checkbox" name="selected_items[]" value="<?php echo $item['id']; ?>" class="item-checkbox"></td>
                                    <td><code><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($item['item_name']); ?></strong>
                                        <?php if (!empty($item['description'])): ?>
                                            <br><small><?php echo htmlspecialchars(substr($item['description'], 0, 50)) . '...'; ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo ucfirst($item['item_type'] ?? 'furniture'); ?></td>
                                    <td>
                                        <?php if (!empty($item['brand'])): ?>
                                            <?php echo htmlspecialchars($item['brand']); ?>
                                            <?php if (!empty($item['model'])): ?>
                                                <br><small>Model: <?php echo htmlspecialchars($item['model']); ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($item['location_section'])): ?>
                                            Sec <?php echo $item['location_section']; ?>
                                            <?php if (!empty($item['location_room'])): ?>
                                                <br><small><?php echo htmlspecialchars($item['location_room']); ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $item['quantity'] ?? 1; ?></td>
                                    <td><?php echo date('M d, Y', strtotime($item['sync_date'])); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function selectAll() {
    document.querySelectorAll('.item-checkbox').forEach(cb => cb.checked = true);
    document.getElementById('selectAllCheckbox').checked = true;
}

function deselectAll() {
    document.querySelectorAll('.item-checkbox').forEach(cb => cb.checked = false);
    document.getElementById('selectAllCheckbox').checked = false;
}

function toggleAll(source) {
    document.querySelectorAll('.item-checkbox').forEach(cb => cb.checked = source.checked);
}
</script>

<style>
.import-tools {
    padding: 20px 24px;
    display: flex;
    gap: 12px;
    border-bottom: 1px solid var(--gray-200);
    background: var(--gray-50);
    flex-wrap: wrap;
}

.import-table {
    padding: 20px 24px;
    overflow-x: auto;
}

.import-table table {
    width: 100%;
    border-collapse: collapse;
}

.import-table th {
    text-align: left;
    padding: 12px;
    background: var(--gray-100);
    font-weight: 600;
    color: var(--gray-700);
    border-bottom: 2px solid var(--gray-300);
}

.import-table td {
    padding: 12px;
    border-bottom: 1px solid var(--gray-200);
    vertical-align: top;
}

.import-table tr:hover {
    background: var(--gray-50);
}

.import-table code {
    background: var(--gray-100);
    padding: 2px 6px;
    border-radius: 4px;
    font-size: 0.875rem;
}

.import-table small {
    color: var(--gray-500);
    font-size: 0.75rem;
}

.alert {
    padding: 16px 24px;
    margin: 20px 24px;
    border-radius: var(--radius);
    background: #d1fae5;
    color: #065f46;
    border: 1px solid #10b981;
}

@media (max-width: 768px) {
    .import-tools {
        flex-direction: column;
    }
    
    .import-table {
        padding: 16px;
    }
    
    .import-table th,
    .import-table td {
        padding: 8px;
        font-size: 0.875rem;
    }
}
</style>

<?php include __DIR__ . '/_footer.php'; ?>