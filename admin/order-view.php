<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// admin/order-view.php
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

$orderId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($orderId <= 0) {
    die('Invalid order ID');
}

// Handle admin status updates: only the next steps in ORDER_NEXT_STATUS (includes/sales.php) are allowed
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['new_status'])) {
    $newStatus = (string)$_POST['new_status'];
    $cur = $db->prepare("SELECT order_status FROM orders WHERE order_id = :id");
    $cur->execute([':id' => $orderId]);
    $from = (string)$cur->fetchColumn();

    if (!in_array($newStatus, ORDER_NEXT_STATUS[$from] ?? [], true)) {
        $_SESSION['order_flash'] = 'That status change is not allowed for this order.';
    } else {
        $db->prepare("UPDATE orders SET order_status = :st, updated_at = NOW() WHERE order_id = :id AND order_status = :from")
           ->execute([':st' => $newStatus, ':id' => $orderId, ':from' => $from]);
        if (in_array($newStatus, ['cancelled', 'refunded'], true)) store_release_order_cars($db, $orderId);
    }
    header("Location: order-view.php?id=" . $orderId);
    exit;
}
$orderFlash = $_SESSION['order_flash'] ?? '';
unset($_SESSION['order_flash']);

// Load order
$stmt = $db->prepare("
    SELECT order_id, buyer_id, total_amount, order_status, payment_method,
           shipping_address, shipping_city, shipping_country, delivery_method, delivery_date,
           created_at, updated_at
    FROM orders
    WHERE order_id = :id
    LIMIT 1
");
$stmt->execute([':id' => $orderId]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    die('Order not found');
}

// Load items
$stmt = $db->prepare("
    SELECT oi.order_item_id, oi.item_type, oi.item_id, oi.quantity, oi.price, oi.subtotal,
           c.brand, c.model, c.trim_level, c.year
    FROM order_items oi
    LEFT JOIN cars c ON oi.item_type = 'car' AND c.car_id = oi.item_id
    WHERE oi.order_id = :id
    ORDER BY oi.order_item_id ASC
");
$stmt->execute([':id' => $orderId]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Helper: suggest next status options based on current status
$currentStatus = $order['order_status'];
$nextOptions = ORDER_NEXT_STATUS[$currentStatus] ?? [];
?>
<?php admin_header('Order details', 'orders'); ?>

<h1 class="page-title">Order #<?php echo (int)$order['order_id']; ?></h1>

<p class="page-subtitle">
    Status: <?php echo store_order_badge($order); ?> ·
    Payment: <strong><?php echo $order['payment_method'] === 'cash' ? 'Cash at handover' : 'Paystack (online)'; ?></strong> ·
    Total: ₵<?php echo number_format((float)$order['total_amount'], 2); ?> ·
    Buyer ID: <?php echo (int)$order['buyer_id']; ?>
</p>

<section class="card">
    <h3 style="margin-top:0;">Admin actions</h3>
    <?php if ($orderFlash): ?><div class="alert alert-error"><?php echo h($orderFlash); ?></div><?php endif; ?>
    <?php if (store_is_cash_due($order)): ?>
        <div class="alert alert-info" style="margin-bottom:0.8rem;">Cash order: collect <strong><?php echo store_price($order['total_amount']); ?></strong> at handover, give a receipt, then choose <strong>Paid (cash received)</strong>. If the customer doesn't come, choose Cancelled to put the car back on sale.</div>
    <?php endif; ?>

    <?php if (!empty($nextOptions)): ?>
        <form method="post" class="row">
            <label class="badge">Update status</label>
            <select name="new_status">
                <?php foreach ($nextOptions as $st): ?>
                    <option value="<?php echo h($st); ?>"><?php echo h(ORDER_STATUS_LABELS[$st] ?? ucfirst($st)); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-primary" type="submit">Save</button>
        </form>
        <p style="color:#9ca3af;margin-top:0.6rem;font-size:0.85rem;">
            Tip: Only mark <strong>delivered</strong> once the customer has received the car.
            Cancelling or refunding puts the car back on sale. Unpaid orders are cancelled automatically after <?php echo UNPAID_ORDER_HOURS; ?> hours.
        </p>
    <?php else: ?>
        <p style="color:#9ca3af;">No actions available for this status.</p>
    <?php endif; ?>
</section>

<section class="card">
    <h3 style="margin-top:0;">Handover</h3>
    <p><strong><?php echo ($order['delivery_method'] ?? 'pickup') === 'delivery' ? 'Deliver to the customer' : 'Customer picks up at the showroom'; ?></strong>
       <?php if (!empty($order['delivery_date'])): ?> · <?php echo h(date('l j F Y', strtotime($order['delivery_date']))); ?><?php endif; ?></p>
    <?php if (($order['delivery_method'] ?? 'pickup') === 'delivery' || trim((string)$order['shipping_address']) !== ''): ?>
        <p><?php echo nl2br(h($order['shipping_address'])); ?></p>
        <p><?php echo h($order['shipping_city']); ?>, <?php echo h($order['shipping_country']); ?></p>
    <?php endif; ?>
    <p style="color:#9ca3af;font-size:0.85rem;">
        Created: <?php echo h($order['created_at']); ?> · Updated: <?php echo h($order['updated_at']); ?>
    </p>
</section>

<section class="card">
    <h3 style="margin-top:0;">Items</h3>
    <?php if (empty($items)): ?>
        <p style="color:#9ca3af;">No items for this order.</p>
    <?php else: ?>
        <table>
            <thead>
            <tr>
                <th>Car</th>
                <th>Qty</th>
                <th>Price</th>
                <th>Subtotal</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr>
                    <td>
                        <?php if ($it['item_type'] === 'car' && $it['brand'] !== null): ?>
                            <strong><?php echo h(store_car_title($it, false)); ?></strong>
                            <span class="muted small"> · <?php echo (int)$it['year']; ?> · #<?php echo (int)$it['item_id']; ?></span>
                        <?php else: ?>
                            <span class="muted">Removed item #<?php echo (int)$it['item_id']; ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo (int)$it['quantity']; ?></td>
                    <td><?php echo store_price($it['price']); ?></td>
                    <td><?php echo store_price($it['subtotal']); ?></td>
                    <td>
                        <?php if ($it['item_type'] === 'car' && $it['brand'] !== null): ?>
                            <a href="edit-car.php?id=<?php echo (int)$it['item_id']; ?>">Open car</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>


<?php admin_footer(); ?>
