<?php
require_once 'config.php';
require_once 'header.php';

// Get dashboard statistics from specifications
$db = new Database();

// Total products
$db->query('SELECT COUNT(*) as total FROM products WHERE status = "active"');
$total_products = $db->single()['total'];

// Low stock specifications
$db->query('
    SELECT COUNT(*) as total
    FROM product_specifications ps
    JOIN products p ON ps.product_id = p.product_id
    WHERE ps.current_stock <= ps.min_stock_level AND ps.current_stock > 0
    AND ps.status = "active" AND p.status = "active"
');
$low_stock_count = $db->single()['total'];

// Out of stock specifications
$db->query('
    SELECT COUNT(*) as total
    FROM product_specifications ps
    JOIN products p ON ps.product_id = p.product_id
    WHERE ps.current_stock = 0
    AND ps.status = "active" AND p.status = "active"
');
$out_of_stock_count = $db->single()['total'];

// Total sales today
$db->query('SELECT COALESCE(SUM(final_amount), 0) as total FROM sales WHERE DATE(sale_date) = CURDATE()');
$today_sales = $db->single()['total'];

// Recent sales
$db->query('SELECT s.*, u.full_name FROM sales s JOIN users u ON s.user_id = u.user_id ORDER BY s.sale_date DESC LIMIT 5');
$recent_sales = $db->resultset();

// Low stock products with specifications
$db->query('
    SELECT p.product_name, p.product_code, ps.specification_name, ps.current_stock, ps.unit, ps.min_stock_level
    FROM products p
    JOIN product_specifications ps ON p.product_id = ps.product_id
    WHERE ps.current_stock <= ps.min_stock_level AND p.status = "active" AND ps.status = "active"
    ORDER BY ps.current_stock ASC
    LIMIT 5
');
$low_stock_products = $db->resultset();

// Expiring soon products (from batches)
$db->query('
    SELECT p.product_name, p.product_code, ps.specification_name, pb.quantity, pb.expiration_date,
           DATEDIFF(pb.expiration_date, CURDATE()) as days_to_expire
    FROM product_batches pb
    JOIN product_specifications ps ON pb.spec_id = ps.spec_id
    JOIN products p ON ps.product_id = p.product_id
    WHERE pb.expiration_date IS NOT NULL
      AND pb.expiration_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
      AND pb.quantity > 0
    ORDER BY pb.expiration_date ASC
    LIMIT 5
');
$expiring_products = $db->resultset();

// Top selling product specifications (last 30 days)
$db->query('
    SELECT p.product_name, ps.specification_name, SUM(si.quantity) as total_sold, SUM(si.total_price) as total_revenue
    FROM sale_items si
    JOIN products p ON si.product_id = p.product_id
    LEFT JOIN product_specifications ps ON si.spec_id = ps.spec_id
    JOIN sales s ON si.sale_id = s.sale_id
    WHERE s.sale_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    GROUP BY p.product_id, si.spec_id
    ORDER BY total_sold DESC
    LIMIT 5
');
$top_products = $db->resultset();
?>

<div class="dashboard-header">
    <div class="d-flex justify-content-between align-items-center">
        <div>
            <h1><i class="fas fa-tachometer-alt"></i> Dashboard</h1>
            <p>Welcome back, <?php echo $_SESSION['full_name']; ?>!</p>
        </div>
        <div class="text-end">
            <h5 class="mb-0"><?php echo formatDate(date('Y-m-d')); ?></h5>
            <small><?php echo date('l'); ?></small>
        </div>
    </div>
</div>

<!-- Statistics Cards -->
<div class="row mb-4">
    <div class="col-xl-3 col-md-6">
        <div class="card stat-card clickable-card" onclick="window.location.href='reports-inventory.php'">
            <div class="card-body">
                <p class="stat-number text-primary"><?php echo number_format($total_products); ?></p>
                <p class="stat-label">Total Products</p>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="card stat-card warning clickable-card" onclick="window.location.href='reports-inventory.php?stock=low'">
            <div class="card-body">
                <p class="stat-number text-warning"><?php echo number_format($low_stock_count); ?></p>
                <p class="stat-label">Low Stock Items</p>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="card stat-card danger clickable-card" onclick="window.location.href='reports-inventory.php?stock=out'">
            <div class="card-body">
                <p class="stat-number text-danger"><?php echo number_format($out_of_stock_count); ?></p>
                <p class="stat-label">Out of Stock Items</p>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="card stat-card success clickable-card" onclick="window.location.href='reports-sales.php'">
            <div class="card-body">
                <p class="stat-number text-success"><?php echo formatCurrency($today_sales); ?></p>
                <p class="stat-label">Today's Sales</p>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <!-- Recent Sales & Quick Actions -->
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0"><i class="fas fa-receipt"></i> Recent Sales</h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Sale #</th>
                                <th>Customer</th>
                                <th>Amount</th>
                                <th>Cashier</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recent_sales as $sale): ?>
                            <tr>
                                <td><strong><?php echo $sale['sale_number']; ?></strong></td>
                                <td><?php echo $sale['customer_name'] ? $sale['customer_name'] : 'Walk-in'; ?></td>
                                <td><strong class="text-success"><?php echo formatCurrency($sale['final_amount']); ?></strong></td>
                                <td><?php echo $sale['full_name']; ?></td>
                                <td><?php echo formatDateTime($sale['sale_date']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($recent_sales)): ?>
                            <tr><td colspan="5" class="text-center">No sales recorded yet</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h5 class="mb-0"><i class="fas fa-bolt"></i> Quick Actions</h5></div>
            <div class="card-body">
                <div class="d-grid gap-2">
                    <a href="sales-new.php" class="btn btn-primary"><i class="fas fa-plus"></i> New Sale</a>
                    <a href="products-add.php" class="btn btn-success"><i class="fas fa-box"></i> Add Product</a>
                    <a href="stock-adjustment.php" class="btn btn-info"><i class="fas fa-exchange-alt"></i> Adjust Stock</a>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row mt-4">
    <!-- Low Stock & Expiring Soon -->
    <div class="col-lg-6">
        <?php if (!empty($low_stock_products)): ?>
        <div class="card">
            <div class="card-header bg-warning text-dark"><h6 class="mb-0"><i class="fas fa-exclamation-triangle"></i> Low Stock Alert</h6></div>
            <div class="list-group list-group-flush">
                <?php foreach (array_slice($low_stock_products, 0, 5) as $p): ?>
                <a href="reports-inventory.php?stock=low" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                    <div><strong><?php echo $p['product_name']; ?></strong> (<?php echo $p['specification_name']; ?>)</div>
                    <span class="badge bg-warning text-dark"><?php echo $p['current_stock']; ?> left</span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <div class="col-lg-6">
        <?php if (!empty($expiring_products)): ?>
        <div class="card">
            <div class="card-header bg-danger text-white"><h6 class="mb-0"><i class="fas fa-calendar-times"></i> Expiring Soon Alert</h6></div>
            <div class="list-group list-group-flush">
                <?php foreach ($expiring_products as $p): ?>
                <a href="reports-expiring.php" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                    <div><strong><?php echo $p['product_name']; ?></strong> (<?php echo $p['specification_name']; ?>)</div>
                    <span class="badge bg-danger"><?php echo $p['days_to_expire']; ?> days left</span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Top Products Chart -->
<?php if (!empty($top_products)): ?>
<div class="row mt-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header"><h5 class="mb-0"><i class="fas fa-chart-line"></i> Top Selling (Last 30 Days)</h5></div>
            <div class="card-body"><canvas id="topProductsChart" height="100"></canvas></div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require_once 'footer.php'; ?>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    <?php if (!empty($top_products)): ?>
    var ctx = document.getElementById('topProductsChart').getContext('2d');
    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: [<?php foreach ($top_products as $p) echo "'" . addslashes($p['product_name'] . ' (' . $p['specification_name'] . ')') . "',"; ?>],
            datasets: [{
                label: 'Quantity Sold',
                data: [<?php foreach ($top_products as $p) echo $p['total_sold'] . ","; ?>],
                backgroundColor: 'rgba(13, 110, 253, 0.8)'
            }]
        },
        options: { responsive: true, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
    });
    <?php endif; ?>
});
</script>