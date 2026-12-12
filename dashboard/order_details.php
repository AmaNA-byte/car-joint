<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// dashboard/order-details.php
require_once '../config/database.php';
require_once __DIR__ . '/../includes/store.php';
require_once '../config/session.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$currentUserId = (int) $_SESSION['user_id'];

$database = new Database();
$db = $database->getConnection();

function h($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

$orderId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($orderId <= 0) {
    header("Location: orders.php"); exit;
}

// Make sure this order belongs to the logged-in user (buyer_id)
$order = null;
try {
    $sql = "SELECT order_id, buyer_id, total_amount, order_status, payment_method, shipping_address, shipping_city, shipping_country, delivery_method, delivery_date, created_at
            FROM orders
            WHERE order_id = :oid AND buyer_id = :bid";
    $stmt = $db->prepare($sql);
    $stmt->execute([
        ':oid' => $orderId,
        ':bid' => $currentUserId
    ]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $order = null;
}

if (!$order) {
    header("Location: orders.php"); exit;
}

// Get order items
$items = [];
try {
    $sql = "SELECT oi.order_item_id, oi.item_type, oi.item_id, oi.quantity, oi.price, oi.subtotal,
                   c.brand, c.model, c.trim_level, c.year
            FROM order_items oi
            LEFT JOIN cars c ON oi.item_type = 'car' AND c.car_id = oi.item_id
            WHERE oi.order_id = :oid";
    $stmt = $db->prepare($sql);
    $stmt->execute([':oid' => $orderId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    // ignore
}
?>
<?php store_header('Order details', 'orders', ['body_class' => 'account']); ?>

    <?php store_account_tabs('orders'); ?>
    <h1 class="page-title">Order #<?php echo (int)$order['order_id']; ?></h1>
    <p class="page-subtitle">
        Status: <?php echo store_order_badge($order); ?> ·
        Total: <?php echo store_price($order['total_amount']); ?> ·
        Placed <?php echo h(date('j M Y, H:i', strtotime($order['created_at']))); ?>
    </p>

    <?php if (store_is_cash_due($order)): ?>
        <div class="guarantee-note" style="margin-bottom:1rem;">
            <?php echo store_icon('wallet', 20); ?>
            <div style="flex:1;"><strong>Pay <?php echo store_price($order['total_amount']); ?> in cash at handover</strong><br>
                <small><?php echo ($order['delivery_method'] ?? 'pickup') === 'delivery' ? 'Pay the driver when the car is delivered' : 'Pay at our showroom when you collect the car'; ?><?php echo !empty($order['delivery_date']) ? ' on ' . h(date('l j F', strtotime($order['delivery_date']))) : ''; ?>. The car is reserved for you until then.</small></div>
        </div>
    <?php endif; ?>

    <section class="card">
        <h2>Getting your car</h2>
        <p><strong><?php echo ($order['delivery_method'] ?? 'pickup') === 'delivery' ? 'Delivery to you' : 'Pickup at our showroom'; ?></strong>
           <?php if (!empty($order['delivery_date'])): ?> on <?php echo h(date('l j F Y', strtotime($order['delivery_date']))); ?><?php endif; ?></p>
        <?php if (($order['delivery_method'] ?? 'pickup') === 'delivery'): ?>
            <p><?php echo nl2br(h($order['shipping_address'])); ?><br><?php echo h($order['shipping_city']); ?>, <?php echo h($order['shipping_country']); ?></p>
        <?php endif; ?>
        <?php $rw = store_return_window($order); $rdays = (int)store_setting('return_days'); ?>
        <?php if ($rw['state'] === 'open'): ?>
            <div class="guarantee-note">
                <?php echo store_icon('refresh', 20); ?>
                <div style="flex:1;"><strong>Money-back guarantee: you can return this car until <?php echo h(date('l j F', strtotime($rw['until']))); ?></strong><br>
                    <small>Not the right car? Ask for a return and we'll arrange it. <a href="../pages/returns.php">See the conditions</a>.</small></div>
                <a class="btn btn-secondary btn-sm" href="../pages/contact.php?topic=return&amp;order=<?php echo (int)$order['order_id']; ?>">Request a return</a>
            </div>
        <?php elseif ($rw['state'] === 'not_yet'): ?>
            <p class="muted small" style="margin:0;">Your <?php echo $rdays; ?>-day money-back guarantee starts on handover (<?php echo h(date('j F', strtotime($rw['from']))); ?>) and runs until <?php echo h(date('j F Y', strtotime($rw['until']))); ?>. <a href="../pages/returns.php">See the conditions</a>.</p>
        <?php elseif ($rw['state'] === 'closed'): ?>
            <p class="muted small" style="margin:0;">The <?php echo $rdays; ?>-day return period for this order ended on <?php echo h(date('j F Y', strtotime($rw['until']))); ?>.</p>
        <?php else: ?>
            <p class="muted small" style="margin:0;">Once you've paid, you get <?php echo $rdays; ?> days from handover to change your mind. <a href="../pages/returns.php">See the money-back guarantee</a>.</p>
        <?php endif; ?>
        <?php if (in_array($order['order_status'], ['paid', 'processing', 'shipped', 'delivered'], true)): ?>
            <div class="guarantee-note" style="margin-top:0.9rem;">
                <?php echo store_icon('shield', 20); ?>
                <div style="flex:1;"><strong>Want us to register and license it?</strong><br>
                    <small>We handle the registration, licence and ownership paperwork for you.</small></div>
                <a class="btn btn-secondary btn-sm" href="../licensing.php?order=<?php echo (int)$order['order_id']; ?>">Get help</a>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Items in this order</h2>
        <?php if (empty($items)): ?>
            <p>No items found for this order.</p>
        <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead>
                <tr>
                    <th>Car</th>
                    <th>Price</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td>
                            <?php if ($item['item_type'] === 'car' && $item['brand'] !== null): ?>
                                <a href="../car-details.php?id=<?php echo (int)$item['item_id']; ?>"><strong><?php echo h(store_car_title($item, false)); ?></strong></a>
                                <span class="muted small"> · <?php echo (int)$item['year']; ?></span>
                            <?php else: ?>
                                <span class="muted">Item no longer listed</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo store_price($item['subtotal']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>


<?php store_footer(); ?>
