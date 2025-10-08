<?php
require_once 'config.php';
require_once 'header.php';

// Check permissions - Staff cannot adjust stock
if (!canAdjustStock()) {
    $_SESSION['error'] = 'Access denied. You do not have permission to adjust stock.';
    redirect('dashboard.php');
}

// Handle stock adjustment
if ($_POST && isset($_POST['adjust_stock'])) {
    $spec_id = $_POST['spec_id'];
    $adjustment_type = $_POST['adjustment_type'];
    $quantity = (int)$_POST['quantity'];
    $reason = trim($_POST['reason']);

    $errors = array();

    if (empty($spec_id)) $errors[] = 'Please select a product specification';
    if (empty($adjustment_type)) $errors[] = 'Please select adjustment type';
    if (!is_numeric($quantity) || $quantity <= 0) $errors[] = 'Valid quantity is required';
    if (empty($reason)) $errors[] = 'Reason is required';

    $db = new Database();

    // Get product and specification info
    $db->query('
        SELECT ps.*, p.product_name, p.product_code
        FROM product_specifications ps
        JOIN products p ON ps.product_id = p.product_id
        WHERE ps.spec_id = :spec_id
    ');
    $db->bind(':spec_id', $spec_id);
    $spec_info = $db->single();

    if (!$spec_info) {
        $errors[] = 'Product specification not found.';
    }

    if (empty($errors)) {
        try {
            $db->beginTransaction();

            if ($adjustment_type == 'increase') {
                // ADDING a new batch
                $purchase_price = $_POST['purchase_price'];
                $purchase_date = $_POST['purchase_date'];
                $expiration_date = !empty($_POST['expiration_date']) ? $_POST['expiration_date'] : null;

                if (empty($purchase_date)) $errors[] = 'Purchase date is required.';
                if (!is_numeric($purchase_price) || $purchase_price < 0) $errors[] = 'Valid purchase price is required.';

                if (empty($errors)) {
                    // Add new batch
                    $db->query('
                        INSERT INTO product_batches (product_id, spec_id, quantity, purchase_price, purchase_date, expiration_date)
                        VALUES (:product_id, :spec_id, :quantity, :purchase_price, :purchase_date, :expiration_date)
                    ');
                    $db->bind(':product_id', $spec_info['product_id']);
                    $db->bind(':spec_id', $spec_id);
                    $db->bind(':quantity', $quantity);
                    $db->bind(':purchase_price', $purchase_price);
                    $db->bind(':purchase_date', $purchase_date);
                    $db->bind(':expiration_date', $expiration_date);
                    $db->execute();

                    // Update total stock in product_specifications
                    $db->query('UPDATE product_specifications SET current_stock = current_stock + :quantity WHERE spec_id = :spec_id');
                    $db->bind(':quantity', $quantity);
                    $db->bind(':spec_id', $spec_id);
                    $db->execute();

                    $log_message = "Stock In for " . $spec_info['product_name'] . " (" . $spec_info['specification_name'] . "): " . $quantity . " units - " . $reason;
                    $movement_type = 'in';
                }

            } else {
                // REMOVING stock using FIFO
                $quantity_to_remove = $quantity;

                // Get available batches, oldest first
                $db->query('SELECT * FROM product_batches WHERE spec_id = :spec_id AND quantity > 0 ORDER BY purchase_date ASC, batch_id ASC');
                $db->bind(':spec_id', $spec_id);
                $batches = $db->resultset();

                $total_stock = array_reduce($batches, function($sum, $batch) {
                    return $sum + $batch['quantity'];
                }, 0);

                if ($quantity_to_remove > $total_stock) {
                    $errors[] = 'Cannot remove more stock than is available. Available: ' . $total_stock;
                }

                if(empty($errors)) {
                    foreach ($batches as $batch) {
                        if ($quantity_to_remove <= 0) break;

                        $qty_from_this_batch = min($quantity_to_remove, $batch['quantity']);

                        $db->query('UPDATE product_batches SET quantity = quantity - :qty WHERE batch_id = :batch_id');
                        $db->bind(':qty', $qty_from_this_batch);
                        $db->bind(':batch_id', $batch['batch_id']);
                        $db->execute();

                        $quantity_to_remove -= $qty_from_this_batch;
                    }

                    // Update total stock in product_specifications
                    $db->query('UPDATE product_specifications SET current_stock = current_stock - :quantity WHERE spec_id = :spec_id');
                    $db->bind(':quantity', $quantity);
                    $db->bind(':spec_id', $spec_id);
                    $db->execute();

                    $log_message = "Stock Out for " . $spec_info['product_name'] . " (" . $spec_info['specification_name'] . "): " . $quantity . " units - " . $reason;
                    $movement_type = 'out';
                }
            }

            if (empty($errors)) {
                 // Record stock movement
                $db->query('
                    INSERT INTO stock_movements (product_id, spec_id, movement_type, quantity, reason, user_id)
                    VALUES (:product_id, :spec_id, :movement_type, :quantity, :reason, :user_id)
                ');
                $db->bind(':product_id', $spec_info['product_id']);
                $db->bind(':spec_id', $spec_id);
                $db->bind(':movement_type', $movement_type);
                $db->bind(':quantity', $quantity);
                $db->bind(':reason', 'Stock Adjustment: ' . $reason);
                $db->bind(':user_id', $_SESSION['user_id']);
                $db->execute();

                logActivity('stock_adjustment', $log_message, 'stock_movements', $db->lastInsertId());

                $db->endTransaction();
                $_SESSION['success'] = 'Stock adjustment completed successfully!';
                redirect('stock-adjustment.php');
            } else {
                $db->cancelTransaction();
            }

        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->cancelTransaction();
            }
            $errors[] = 'Failed to adjust stock: ' . $e->getMessage();
        }
    }
}

// Get products with specifications
$db = new Database();
$db->query('
    SELECT p.product_id, p.product_code, p.product_name, ps.spec_id, ps.specification_name, ps.current_stock, ps.unit, ps.cost_price
    FROM products p
    JOIN product_specifications ps ON p.product_id = ps.product_id
    WHERE p.status = "active" AND ps.status = "active"
    ORDER BY p.product_name, ps.specification_name
');
$product_specs = $db->resultset();

// Group specs by product
$products_grouped = [];
foreach ($product_specs as $spec) {
    if (!isset($products_grouped[$spec['product_id']])) {
        $products_grouped[$spec['product_id']] = [
            'product_name' => $spec['product_name'],
            'product_code' => $spec['product_code'],
            'specifications' => []
        ];
    }
    $products_grouped[$spec['product_id']]['specifications'][] = $spec;
}


// Get recent adjustments
$db->query('
    SELECT sm.*, p.product_name, p.product_code, ps.specification_name, u.full_name
    FROM stock_movements sm
    JOIN product_specifications ps ON sm.spec_id = ps.spec_id
    JOIN products p ON ps.product_id = p.product_id
    JOIN users u ON sm.user_id = u.user_id
    WHERE sm.reason LIKE "Stock Adjustment:%"
    ORDER BY sm.movement_date DESC
    LIMIT 20
');
$recent_adjustments = $db->resultset();
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2><i class="fas fa-balance-scale"></i> Stock Adjustment</h2>
    <a href="stock-movement.php" class="btn btn-secondary">
        <i class="fas fa-exchange-alt"></i> View All Movements
    </a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger">
    <i class="fas fa-exclamation-triangle"></i>
    <ul class="mb-0">
        <?php foreach ($errors as $error): ?>
            <li><?php echo $error; ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if (isset($_SESSION['success'])): ?>
<div class="alert alert-success alert-dismissible fade show">
    <i class="fas fa-check"></i> <?php echo $_SESSION['success']; unset($_SESSION['success']); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="row">
    <!-- Adjustment Form -->
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0"><i class="fas fa-edit"></i> Stock Adjustment Form</h5>
            </div>
            <div class="card-body">
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Product Specification *</label>
                        <select class="form-control" name="spec_id" id="specSelect" required>
                            <option value="">Select Product Specification</option>
                            <?php foreach ($products_grouped as $product): ?>
                                <optgroup label="<?php echo htmlspecialchars($product['product_name'] . ' (' . $product['product_code'] . ')'); ?>">
                                    <?php foreach ($product['specifications'] as $spec): ?>
                                        <option value="<?php echo $spec['spec_id']; ?>"
                                                data-stock="<?php echo $spec['current_stock']; ?>"
                                                data-unit="<?php echo htmlspecialchars($spec['unit']); ?>"
                                                data-cost="<?php echo $spec['cost_price']; ?>">
                                            <?php echo htmlspecialchars($spec['specification_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Current Stock</label>
                        <input type="text" class="form-control" id="currentStock" readonly>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Adjustment Type *</label>
                        <select class="form-control" name="adjustment_type" id="adjustmentType" required>
                            <option value="">Select Type</option>
                            <option value="increase">Increase Stock (Add New Batch)</option>
                            <option value="decrease">Decrease Stock (Apply FIFO)</option>
                        </select>
                    </div>

                    <div id="newBatchFields" style="display:none; border-left: 3px solid #17a2b8; padding-left: 15px; margin-bottom: 15px;">
                        <h6>New Batch Details</h6>
                        <div class="mb-3">
                            <label class="form-label">Purchase Price *</label>
                            <div class="input-group">
                                <span class="input-group-text">₱</span>
                                <input type="number" step="0.01" class="form-control" name="purchase_price" id="purchasePrice">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Purchase Date *</label>
                            <input type="date" class="form-control" name="purchase_date" value="<?php echo date('Y-m-d'); ?>">
                        </div>
                         <div class="mb-3">
                            <label class="form-label">Expiration Date</label>
                            <input type="date" class="form-control" name="expiration_date">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Quantity *</label>
                        <input type="number" class="form-control" name="quantity" min="1" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Reason *</label>
                        <textarea class="form-control" name="reason" rows="3" required placeholder="e.g., Physical count correction, Damaged goods, etc."></textarea>
                    </div>

                    <div class="d-grid">
                        <button type="submit" name="adjust_stock" class="btn btn-warning">
                            <i class="fas fa-balance-scale"></i> Adjust Stock
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Recent Adjustments -->
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0"><i class="fas fa-history"></i> Recent Adjustments</h5>
            </div>
            <div class="card-body">
                <?php if (empty($recent_adjustments)): ?>
                    <div class="text-center text-muted py-4">
                        <i class="fas fa-balance-scale fa-3x mb-3"></i>
                        <p>No stock adjustments recorded yet</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-striped">
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Type</th>
                                    <th>Qty</th>
                                    <th>Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_adjustments as $adj): ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($adj['product_name']); ?></strong><br>
                                        <small class="text-muted"><?php echo htmlspecialchars($adj['specification_name']); ?></small>
                                    </td>
                                    <td>
                                        <span class="badge bg-<?php echo $adj['movement_type'] == 'in' ? 'success' : 'danger'; ?>">
                                            <?php echo $adj['movement_type'] == 'in' ? 'IN' : 'OUT'; ?>
                                        </span>
                                    </td>
                                    <td><?php echo $adj['quantity']; ?></td>
                                    <td><?php echo formatDate($adj['movement_date']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once 'footer.php'; ?>

<script>
document.getElementById('specSelect').addEventListener('change', function() {
    var selectedOption = this.options[this.selectedIndex];
    var currentStock = selectedOption.getAttribute('data-stock');
    var unit = selectedOption.getAttribute('data-unit');
    var cost = selectedOption.getAttribute('data-cost');

    if (currentStock && unit) {
        document.getElementById('currentStock').value = currentStock + ' ' + unit;
    } else {
        document.getElementById('currentStock').value = '';
    }

    if (cost) {
        document.getElementById('purchasePrice').value = cost;
    }
});

document.getElementById('adjustmentType').addEventListener('change', function() {
    var newBatchFields = document.getElementById('newBatchFields');
    if (this.value === 'increase') {
        newBatchFields.style.display = 'block';
    } else {
        newBatchFields.style.display = 'none';
    }
});

// Trigger change event on page load if a spec is already selected (e.g. on form error)
document.getElementById('specSelect').dispatchEvent(new Event('change'));
document.getElementById('adjustmentType').dispatchEvent(new Event('change'));

</script>
<style>
#specSelect .badge {
    font-size: 0.8em;
}
</style>