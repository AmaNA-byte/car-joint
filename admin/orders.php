<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

$statusFilter = $_GET['status'] ?? '';

$sql = "SELECT o.order_id, o.buyer_id, o.total_amount, o.order_status, o.payment_method, o.created_at,
               u.first_name, u.last_name, u.email,
               (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.order_id) AS items
        FROM orders o LEFT JOIN users u ON u.user_id = o.buyer_id
        WHERE 1=1";
$params = [];

if ($statusFilter !== '') {
    $sql .= " AND o.order_status = :st";
    $params[':st'] = $statusFilter;
}

$sql .= " ORDER BY o.created_at DESC";

try {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("admin orders: " . $e->getMessage());
    $orders = [];
}
?>
<?php admin_header('Orders', 'orders'); ?>

<h1 class="page-title">Orders</h1>
<p class="page-subtitle">View all orders placed with <?php echo store_e(STORE_NAME); ?>.</p>

<form method="get" class="filters filters-inline">
    <select name="status">
        <option value="">Any status</option>
        <?php foreach (['pending_payment','paid','processing','shipped','delivered','cancelled','refunded'] as $st): ?>
            <option value="<?php echo h($st); ?>" <?php if ($statusFilter === $st) echo 'selected'; ?>>
                <?php echo ucfirst(str_replace('_',' ',$st)); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <button class="btn btn-secondary" type="submit">Filter</button>
</form>

<section class="card">
    <?php if (empty($orders)): ?>
        <p style="color:#9ca3af;">No orders yet.</p>
    <?php else: ?>
        <div class="table-wrap">
        <table>
            <thead>
            <tr><th>Order</th><th>Customer</th><th>Status</th><th class="num">Total</th><th>Placed</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($orders as $o): $name = trim(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '')) ?: 'Customer #' . (int)$o['buyer_id']; ?>
                <tr>
                    <td><strong>#<?php echo (int)$o['order_id']; ?></strong><br><small class="muted"><?php echo (int)$o['items']; ?> <?php echo (int)$o['items'] === 1 ? 'item' : 'items'; ?></small></td>
                    <td><strong><?php echo store_e($name); ?></strong><?php if (!empty($o['email'])): ?><br><a class="small" href="mailto:<?php echo store_e($o['email']); ?>"><?php echo store_e($o['email']); ?></a><?php endif; ?></td>
                    <td><?php echo store_order_badge($o); ?><br><small class="muted"><?php echo $o['payment_method'] === 'cash' ? 'Cash at handover' : 'Paystack'; ?></small></td>
                    <td class="num"><strong><?php echo store_price($o['total_amount']); ?></strong></td>
                    <td><?php echo store_e(admin_date($o['created_at'])); ?></td>
                    <td class="num"><a class="btn btn-secondary btn-sm" href="order-view.php?id=<?php echo (int)$o['order_id']; ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</section>


<?php admin_footer(); ?>
