<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// cart/order-success.php
require_once '../config/database.php';
require_once __DIR__ . '/../includes/store.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$currentUserId = (int)$_SESSION['user_id'];
$db = (new Database())->getConnection();

function h($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

$orderId = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;
$order = null;

if ($orderId > 0) {
    $stmt = $db->prepare("
        SELECT order_id, buyer_id, total_amount, order_status, payment_method, delivery_method, delivery_date, created_at
        FROM orders
        WHERE order_id = :oid AND buyer_id = :bid
        LIMIT 1
    ");
    $stmt->execute([
        ':oid' => $orderId,
        ':bid' => $currentUserId
    ]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
}
?>
<?php store_header('Order placed', 'orders'); ?>

<div class="card success-card">
    <div class="success-icon"><?php echo store_icon('check', 36); ?></div>
    <h1 class="page-title">Thank you for your order!</h1>
    <?php if ($order): ?>
        <?php if (store_is_cash_due($order)): ?>
            <p class="muted">Your car is reserved for you. Please bring <strong><?php echo store_price($order['total_amount']); ?></strong> in cash
                <?php echo ($order['delivery_method'] ?? 'pickup') === 'delivery' ? 'and pay the driver on delivery' : 'when you collect it from our showroom'; ?>
                <?php if (!empty($order['delivery_date'])): ?>on <strong><?php echo h(date('l j F', strtotime($order['delivery_date']))); ?></strong><?php endif; ?>.
                We'll call you to confirm the time, and give you a receipt when you pay.</p>
        <?php else: ?>
            <p class="muted">We've recorded your order. You can follow its progress from your account.</p>
        <?php endif; ?>
        <dl>
            <dt>Order number</dt><dd>#<?php echo (int)$order['order_id']; ?></dd>
            <dt>Status</dt><dd><?php echo store_order_badge($order); ?></dd>
            <dt>Total</dt><dd><?php echo store_price($order['total_amount']); ?></dd>
            <dt>Placed on</dt><dd><?php echo h(date('j M Y, g:i a', strtotime($order['created_at']))); ?></dd>
        </dl>
    <?php else: ?>
        <p class="muted">Your order has been placed. You can see it in your order history.</p>
    <?php endif; ?>
    <div style="display:flex;gap:0.6rem;justify-content:center;flex-wrap:wrap;">
        <a href="../dashboard/orders.php" class="btn btn-primary">View my orders</a>
        <a href="../cars.php" class="btn btn-secondary">Continue shopping</a>
    </div>
</div>

<?php store_footer(); ?>
