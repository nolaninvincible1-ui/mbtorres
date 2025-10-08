<?php
require_once 'config.php';
require_once 'header.php';

// Generate sale number
$sale_number = 'SALE-' . date('Y') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);

// Get products and group their specifications
$db = new Database();
$db->query('
    SELECT p.product_id, p.product_code, p.product_name, p.description,
           ps.spec_id, ps.specification_name, ps.selling_price, ps.current_stock, ps.unit
    FROM products p
    INNER JOIN product_specifications ps ON p.product_id = ps.product_id
    WHERE p.status = "active" AND ps.status = "active" AND ps.current_stock > 0
    ORDER BY p.product_name, ps.specification_name
');
$all_specs = $db->resultset();

$products_grouped = [];
foreach ($all_specs as $spec) {
    if (!isset($products_grouped[$spec['product_id']])) {
        $products_grouped[$spec['product_id']] = [
            'product_id' => $spec['product_id'],
            'product_name' => $spec['product_name'],
            'product_code' => $spec['product_code'],
            'description' => $spec['description'],
            'specifications' => []
        ];
    }
    $products_grouped[$spec['product_id']]['specifications'][] = $spec;
}


if ($_POST && isset($_POST['complete_sale'])) {
    $customer_name = trim($_POST['customer_name']);
    $payment_method = $_POST['payment_method'];
    $discount_amount = floatval($_POST['discount_amount']);
    $sale_items = json_decode($_POST['sale_items'], true);

    $errors = array();

    if (empty($sale_items)) {
        $errors[] = 'No items in cart';
    }

    $total_amount = 0;
    foreach ($sale_items as $item) {
        $total_amount += $item['total'];
    }

    $final_amount = $total_amount - $discount_amount;

    if (empty($errors)) {
        $db = new Database();
        try {
            $db->beginTransaction();

            // Insert sale record
            $db->query('
                INSERT INTO sales (sale_number, customer_name, total_amount, discount_amount, final_amount, payment_method, user_id)
                VALUES (:sale_number, :customer_name, :total_amount, :discount_amount, :final_amount, :payment_method, :user_id)
            ');
            $db->bind(':sale_number', $sale_number);
            $db->bind(':customer_name', $customer_name);
            $db->bind(':total_amount', $total_amount);
            $db->bind(':discount_amount', $discount_amount);
            $db->bind(':final_amount', $final_amount);
            $db->bind(':payment_method', $payment_method);
            $db->bind(':user_id', $_SESSION['user_id']);
            $db->execute();
            $sale_id = $db->lastInsertId();

            // Process each item in the cart
            foreach ($sale_items as $item) {
                $spec_id = $item['spec_id'];
                $quantity_to_sell = $item['quantity'];

                // Get product info for logging and check stock
                $db->query('
                    SELECT p.product_name, ps.specification_name, ps.current_stock
                    FROM product_specifications ps
                    JOIN products p ON ps.product_id = p.product_id
                    WHERE ps.spec_id = :spec_id
                ');
                $db->bind(':spec_id', $spec_id);
                $spec_info = $db->single();

                if (!$spec_info) {
                    throw new Exception("Product specification not found for ID: " . $spec_id);
                }

                if ($quantity_to_sell > $spec_info['current_stock']) {
                     throw new Exception("Not enough stock for " . htmlspecialchars($spec_info['product_name']) . " (" . htmlspecialchars($spec_info['specification_name']) . "). Required: $quantity_to_sell, Available: " . $spec_info['current_stock']);
                }

                // Insert sale item record
                $db->query('
                    INSERT INTO sale_items (sale_id, product_id, spec_id, quantity, unit_price, total_price)
                    VALUES (:sale_id, :product_id, :spec_id, :quantity, :unit_price, :total_price)
                ');
                $db->bind(':sale_id', $sale_id);
                $db->bind(':product_id', $item['product_id']);
                $db->bind(':spec_id', $item['spec_id']);
                $db->bind(':quantity', $item['quantity']);
                $db->bind(':unit_price', $item['price']);
                $db->bind(':total_price', $item['total']);
                $db->execute();

                // Get batches for this spec, oldest first, and lock rows
                $db->query('SELECT * FROM product_batches WHERE spec_id = :spec_id AND quantity > 0 ORDER BY purchase_date ASC, batch_id ASC FOR UPDATE');
                $db->bind(':spec_id', $spec_id);
                $batches = $db->resultset();

                // Deduct from batches using FIFO
                $remaining_to_sell = $quantity_to_sell;
                foreach ($batches as $batch) {
                    if ($remaining_to_sell <= 0) break;

                    $qty_from_this_batch = min($remaining_to_sell, $batch['quantity']);

                    $db->query('UPDATE product_batches SET quantity = quantity - :qty WHERE batch_id = :batch_id');
                    $db->bind(':qty', $qty_from_this_batch);
                    $db->bind(':batch_id', $batch['batch_id']);
                    $db->execute();

                    $remaining_to_sell -= $qty_from_this_batch;
                }

                // Update total stock in product_specifications table
                $old_stock_total = $spec_info['current_stock'];
                $new_stock_total = $old_stock_total - $quantity_to_sell;
                $db->query('UPDATE product_specifications SET current_stock = :new_stock WHERE spec_id = :spec_id');
                $db->bind(':new_stock', $new_stock_total);
                $db->bind(':spec_id', $spec_id);
                $db->execute();

                // Log stock movement
                $db->query('
                    INSERT INTO stock_movements (product_id, spec_id, movement_type, quantity, reason, user_id)
                    VALUES (:product_id, :spec_id, "out", :quantity, :reason, :user_id)
                ');
                $db->bind(':product_id', $item['product_id']);
                $db->bind(':spec_id', $item['spec_id']);
                $db->bind(':quantity', $item['quantity']);
                $db->bind(':reason', 'Sale #' . $sale_number);
                $db->bind(':user_id', $_SESSION['user_id']);
                $db->execute();

                // Log activity and notifications
                $sale_desc = 'Sale #' . $sale_number . ' - ' . $spec_info['product_name'] . ' (' . $spec_info['specification_name'] . ') - ' . $quantity_to_sell . ' units sold';
                logActivity('sale', $sale_desc, 'stock_movements', null,
                    array('old_stock' => $old_stock_total),
                    array('new_stock' => $new_stock_total)
                );

                if (file_exists('email-notifications.php')) {
                    require_once 'email-notifications.php';
                    checkAndNotifyStockChange($spec_id, $old_stock_total, $new_stock_total);
                }
            }

            // Log sale completion
            logActivity('sale_completed', 'Sale completed: ' . $sale_number . ' - Total: ' . formatCurrency($final_amount), 'sales', $sale_id,
                null,
                array(
                    'sale_number' => $sale_number,
                    'total_amount' => $total_amount,
                    'final_amount' => $final_amount,
                    'items_count' => count($sale_items)
                )
            );

            $db->endTransaction();
            $_SESSION['success'] = 'Sale completed successfully!';
            redirect('sales-view.php?id=' . $sale_id);

        } catch (Exception $e) {
            if($db->inTransaction()) {
                $db->cancelTransaction();
            }
            $errors[] = 'Failed to process sale: ' . $e->getMessage();
        }
    }
}
?>

<!-- Header -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-plus-circle text-primary"></i> New Sale</h2>
        <p class="text-muted mb-0">Process a new sale transaction</p>
    </div>
    <a href="sales.php" class="btn btn-outline-secondary">
        <i class="fas fa-arrow-left"></i> Back to Sales
    </a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger alert-dismissible fade show animate__animated animate__shakeX">
    <i class="fas fa-exclamation-triangle"></i>
    <strong>Error!</strong>
    <ul class="mb-0 mt-2">
        <?php foreach ($errors as $error): ?>
            <li><?php echo $error; ?></li>
        <?php endforeach; ?>
    </ul>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<div class="row g-4">
    <!-- Product Selection -->
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><i class="fas fa-search"></i> Product Selection</h5>
            </div>
            <div class="card-body">
                <div class="input-group mb-4">
                    <span class="input-group-text"><i class="fas fa-search"></i></span>
                    <input type="text" id="productSearch" class="form-control form-control-lg" placeholder="Search products by name or code...">
                </div>

                <div class="row g-3" id="productGrid">
                    <?php foreach ($products_grouped as $product): ?>
                    <div class="col-lg-4 col-md-6 product-item"
                         data-name="<?php echo strtolower(htmlspecialchars($product['product_name'])); ?>"
                         data-code="<?php echo strtolower(htmlspecialchars($product['product_code'])); ?>">
                        <div class="card product-card h-100"
                             onclick='openSpecModal(<?php echo json_encode($product, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                            <div class="card-body d-flex flex-column">
                                <h5 class="card-title text-center flex-grow-1"><?php echo htmlspecialchars($product['product_name']); ?></h5>
                                <p class="text-muted small text-center mb-2"><?php echo htmlspecialchars($product['product_code']); ?></p>
                                <ul class="list-group list-group-flush small">
                                <?php foreach (array_slice($product['specifications'], 0, 3) as $spec): ?>
                                    <li class="list-group-item d-flex justify-content-between align-items-center px-0 py-1">
                                        <span><?php echo htmlspecialchars($spec['specification_name']); ?></span>
                                        <span class="badge bg-light text-dark"><?php echo formatCurrency($spec['selling_price']); ?></span>
                                    </li>
                                <?php endforeach; ?>
                                <?php if(count($product['specifications']) > 3): ?>
                                    <li class="list-group-item px-0 py-1 text-center text-muted">...and more</li>
                                <?php endif; ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php if (empty($products_grouped)): ?>
                <div class="text-center py-5">
                    <i class="fas fa-box-open fa-3x text-muted mb-3"></i>
                    <h5 class="text-muted">No products available</h5>
                    <p class="text-muted">All products are out of stock or no products have been added yet.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Shopping Cart -->
    <div class="col-lg-4">
        <div class="card shadow-sm position-sticky" style="top: 90px;">
            <div class="card-header bg-success text-white">
                <h5 class="mb-0"><i class="fas fa-shopping-cart"></i> Sale Items</h5>
            </div>
            <div class="card-body">
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Sale Number</label>
                        <input type="text" class="form-control" value="<?php echo $sale_number; ?>" readonly>
                    </div>
                    <div class="mb-4">
                        <label class="form-label fw-bold">Customer Name</label>
                        <input type="text" class="form-control" name="customer_name" placeholder="Optional - Walk-in customer">
                    </div>
                    <div id="cartItems" class="mb-3">
                        <div class="text-center text-muted py-4">
                            <i class="fas fa-shopping-cart fa-3x opacity-25 mb-3"></i>
                            <p>No items in cart</p>
                        </div>
                    </div>
                    <div class="totals-section border-top pt-3">
                        <div class="d-flex justify-content-between mb-2">
                            <span>Subtotal:</span>
                            <span id="subtotal" class="fw-bold">₱0.00</span>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Discount</label>
                            <div class="input-group">
                                <span class="input-group-text">₱</span>
                                <input type="number" step="0.01" class="form-control" name="discount_amount" id="discount" value="0" min="0">
                            </div>
                        </div>
                        <div class="d-flex justify-content-between mb-3 p-3 bg-light rounded">
                            <span class="fw-bold fs-5 text-success">Total:</span>
                            <span id="total" class="fw-bold fs-5 text-success">₱0.00</span>
                        </div>
                        <div class="mb-4">
                            <label class="form-label fw-bold">Payment Method</label>
                            <select class="form-select" name="payment_method" required>
                                <option value="cash">Cash</option>
                                <option value="credit">Credit Card</option>
                                <option value="debit">Debit Card</option>
                            </select>
                        </div>
                        <input type="hidden" name="sale_items" id="saleItemsJson">
                        <button type="submit" name="complete_sale" class="btn btn-success btn-lg w-100" id="completeSaleBtn" disabled>
                            <i class="fas fa-check"></i> Complete Sale
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Specification Modal -->
<div class="modal fade" id="specModal" tabindex="-1" aria-labelledby="specModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="specModalLabel">Select Specification</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <h6 id="modalProductName"></h6>
        <div id="specificationsList" class="list-group">
          <!-- Specifications will be loaded here by JavaScript -->
        </div>
        <div class="mt-3">
            <label for="modalQuantity" class="form-label">Quantity:</label>
            <input type="number" class="form-control" id="modalQuantity" value="1" min="1">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" id="addToCartBtn">Add to Cart</button>
      </div>
    </div>
  </div>
</div>

<script>
var cart = [];
var currentProduct = null;
var specModal = new bootstrap.Modal(document.getElementById('specModal'));

document.getElementById('productSearch').addEventListener('input', function() {
    var searchTerm = this.value.toLowerCase().trim();
    document.querySelectorAll('.product-item').forEach(item => {
        var name = item.dataset.name;
        var code = item.dataset.code;
        if (name.includes(searchTerm) || code.includes(searchTerm)) {
            item.style.display = 'block';
        } else {
            item.style.display = 'none';
        }
    });
});

function openSpecModal(product) {
    currentProduct = product;
    document.getElementById('modalProductName').textContent = product.product_name;
    var specList = document.getElementById('specificationsList');
    specList.innerHTML = '';
    product.specifications.forEach(spec => {
        specList.innerHTML += `
            <label class="list-group-item list-group-item-action">
                <input class="form-check-input me-1" type="radio" name="spec_id" value="${spec.spec_id}" data-spec='${JSON.stringify(spec)}'>
                ${spec.specification_name} - ${formatCurrency(spec.selling_price)} (Stock: ${spec.current_stock})
            </label>
        `;
    });
    document.getElementById('modalQuantity').value = 1;
    specModal.show();
}

document.getElementById('addToCartBtn').addEventListener('click', function() {
    var selectedSpecRadio = document.querySelector('input[name="spec_id"]:checked');
    if (!selectedSpecRadio) {
        showNotification('Please select a specification.', 'warning');
        return;
    }

    var spec = JSON.parse(selectedSpecRadio.dataset.spec);
    var quantity = parseInt(document.getElementById('modalQuantity').value);

    if (quantity > spec.current_stock) {
        showNotification('Not enough stock. Available: ' + spec.current_stock, 'warning');
        return;
    }

    var existingItem = cart.find(item => item.spec_id === spec.spec_id);
    if (existingItem) {
        if (existingItem.quantity + quantity > spec.current_stock) {
            showNotification('Cannot add more. Total quantity would exceed stock limit.', 'warning');
            return;
        }
        existingItem.quantity += quantity;
        existingItem.total = existingItem.quantity * existingItem.price;
    } else {
        cart.push({
            product_id: spec.product_id,
            spec_id: spec.spec_id,
            name: currentProduct.product_name,
            specification: spec.specification_name,
            price: parseFloat(spec.selling_price),
            quantity: quantity,
            max_stock: parseInt(spec.current_stock),
            total: quantity * parseFloat(spec.selling_price)
        });
    }

    updateCartDisplay();
    specModal.hide();
    showNotification('Item added to cart!', 'success');
});

function removeFromCart(specId) {
    cart = cart.filter(item => item.spec_id != specId);
    updateCartDisplay();
}

function updateQuantity(specId, change) {
    var item = cart.find(item => item.spec_id == specId);
    if (item) {
        var newQuantity = item.quantity + change;
        if (newQuantity <= 0) {
            removeFromCart(specId);
        } else if (newQuantity <= item.max_stock) {
            item.quantity = newQuantity;
            item.total = item.quantity * item.price;
            updateCartDisplay();
        } else {
            showNotification('Cannot exceed stock limit of ' + item.max_stock, 'warning');
        }
    }
}

function updateCartDisplay() {
    var cartItemsDiv = document.getElementById('cartItems');
    if (cart.length === 0) {
        cartItemsDiv.innerHTML = '<div class="text-center text-muted py-4"><i class="fas fa-shopping-cart fa-3x opacity-25 mb-3"></i><p>No items in cart</p></div>';
        document.getElementById('completeSaleBtn').disabled = true;
    } else {
        cartItemsDiv.innerHTML = cart.map(item => `
            <div class="cart-item">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6 class="mb-0">${item.name} (${item.specification})</h6>
                        <small>${formatCurrency(item.price)} x ${item.quantity}</small>
                    </div>
                    <div class="d-flex align-items-center">
                        <strong class="me-3">${formatCurrency(item.total)}</strong>
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeFromCart(${item.spec_id})">&times;</button>
                    </div>
                </div>
            </div>
        `).join('');
        document.getElementById('completeSaleBtn').disabled = false;
    }
    updateTotals();
    document.getElementById('saleItemsJson').value = JSON.stringify(cart);
}

function updateTotals() {
    var subtotal = cart.reduce((sum, item) => sum + item.total, 0);
    var discount = parseFloat(document.getElementById('discount').value) || 0;
    var total = Math.max(0, subtotal - discount);
    document.getElementById('subtotal').textContent = formatCurrency(subtotal);
    document.getElementById('total').textContent = formatCurrency(total);
}

function formatCurrency(amount) {
    return '₱' + parseFloat(amount).toFixed(2).replace(/\d(?=(\d{3})+\.)/g, '$&,');
}

function showNotification(message, type = 'info') {
    var notification = document.createElement('div');
    notification.className = `alert alert-${type} alert-dismissible fade show position-fixed`;
    notification.style.cssText = 'top: 20px; right: 20px; z-index: 1050;';
    notification.innerHTML = `${message}<button type="button" class="btn-close" data-bs-dismiss="alert"></button>`;
    document.body.appendChild(notification);
    setTimeout(() => notification.remove(), 3000);
}

document.getElementById('discount').addEventListener('input', updateTotals);
</script>

<style>
.product-card {
    cursor: pointer;
    transition: all 0.2s ease-in-out;
}
.product-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 0.5rem 1rem rgba(0,0,0,.15);
}
.cart-item {
    border-bottom: 1px solid #eee;
    padding: 10px 0;
}
</style>

<?php require_once 'footer.php'; ?>