<?php
require_once 'config.php';
require_once 'header.php';

// Get all expiring product batches
$db = new Database();
$db->query('
    SELECT
        p.product_name,
        p.product_code,
        ps.specification_name,
        ps.unit,
        pb.quantity,
        pb.expiration_date,
        DATEDIFF(pb.expiration_date, CURDATE()) as days_to_expire
    FROM product_batches pb
    JOIN product_specifications ps ON pb.spec_id = ps.spec_id
    JOIN products p ON ps.product_id = p.product_id
    WHERE pb.expiration_date IS NOT NULL
      AND pb.quantity > 0
    ORDER BY pb.expiration_date ASC
');
$expiring_products = $db->resultset();

?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2><i class="fas fa-calendar-times text-danger"></i> Expiring Products Report</h2>
    <a href="dashboard.php" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Back to Dashboard</a>
</div>

<div class="card">
    <div class="card-header">
        <h5 class="mb-0">All Products with Expiration Dates</h5>
    </div>
    <div class="card-body">
        <?php if (empty($expiring_products)): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i> No products with upcoming expiration dates.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-striped table-hover">
                    <thead class="table-dark">
                        <tr>
                            <th>Product</th>
                            <th>Specification</th>
                            <th>Quantity on Hand</th>
                            <th>Expiration Date</th>
                            <th>Days to Expire</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($expiring_products as $product): ?>
                            <?php
                                $days = $product['days_to_expire'];
                                $status_class = '';
                                $status_text = '';
                                if ($days < 0) {
                                    $status_class = 'table-secondary';
                                    $status_text = 'Expired';
                                } elseif ($days <= 7) {
                                    $status_class = 'table-danger';
                                    $status_text = 'Expires in ' . $days . ' days';
                                } elseif ($days <= 30) {
                                    $status_class = 'table-warning';
                                    $status_text = 'Expires in ' . $days . ' days';
                                } else {
                                    $status_class = 'table-success';
                                    $status_text = 'Expires in ' . $days . ' days';
                                }
                            ?>
                            <tr class="<?php echo $status_class; ?>">
                                <td>
                                    <strong><?php echo htmlspecialchars($product['product_name']); ?></strong>
                                    <br><small class="text-muted"><?php echo htmlspecialchars($product['product_code']); ?></small>
                                </td>
                                <td><?php echo htmlspecialchars($product['specification_name']); ?></td>
                                <td><?php echo $product['quantity'] . ' ' . htmlspecialchars($product['unit']); ?></td>
                                <td><?php echo formatDate($product['expiration_date']); ?></td>
                                <td><?php echo $days; ?></td>
                                <td>
                                    <span class="badge bg-<?php echo str_replace('table-', '', $status_class); ?>">
                                        <?php echo $status_text; ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once 'footer.php'; ?>