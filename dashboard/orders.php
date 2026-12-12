<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// dashboard/orders.php: the customer's account home (orders, cars on hold, totals).
require_once '../config/database.php';
require_once __DIR__ . '/../includes/store.php';
require_once '../config/session.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$currentUserId = (int) $_SESSION['user_id'];
$db = (new Database())->getConnection();

function h($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

const ORDERS_IN_PROGRESS = ['paid', 'pending', 'processing', 'shipped'];
const ORDERS_NOT_SPENT   = ['cancelled', 'refunded', 'pending_payment', 'pending'];

// All orders, with the car(s) in each one
$orders = [];
try {
    $stmt = $db->prepare("SELECT o.order_id, o.total_amount, o.order_status, o.payment_method, o.created_at,
                                 GROUP_CONCAT(CONCAT_WS(' ', c.year, c.brand, c.model, c.trim_level) ORDER BY oi.order_item_id SEPARATOR ', ') AS cars
                          FROM orders o
                          LEFT JOIN order_items oi ON oi.order_id = o.order_id AND oi.item_type = 'car'
                          LEFT JOIN cars c ON c.car_id = oi.item_id
                          WHERE o.buyer_id = :id
                          GROUP BY o.order_id
                          ORDER BY o.created_at DESC");
    $stmt->execute([':id' => $currentUserId]);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log('orders page: ' . $e->getMessage());
}

// Totals
$totalOrders = count($orders);
$inProgress = $delivered = 0;
$totalSpent = 0.0;
foreach ($orders as $o) {
    if (in_array($o['order_status'], ORDERS_IN_PROGRESS, true)) $inProgress++;
    if ($o['order_status'] === 'delivered') $delivered++;
    if (!in_array($o['order_status'], ORDERS_NOT_SPENT, true)) $totalSpent += (float)$o['total_amount'];
}

// Cars this customer is holding (free reservation)
$myHolds = [];
try {
    $stmt = $db->prepare("SELECT r.car_id, r.expires_at, c.brand, c.model, c.trim_level, c.year, c.price
                          FROM reservations r JOIN cars c ON c.car_id = r.car_id
                          WHERE r.user_id = :u AND r.status = 'active' AND r.expires_at > NOW() ORDER BY r.expires_at");
    $stmt->execute([':u' => $currentUserId]);
    $myHolds = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$firstName = $_SESSION['first_name'] ?? '';
store_header('My orders', 'orders', ['body_class' => 'account']);
?>

    <?php store_account_tabs('orders'); ?>
    <h1 class="page-title">My orders</h1>
    <p class="page-subtitle">Welcome back<?php echo $firstName !== '' ? ', ' . h($firstName) : ''; ?>. Track your orders and the cars you're holding.</p>

    <section class="stats-grid">
        <div class="stat-card">
            <h4>Total orders</h4>
            <p><?php echo $totalOrders; ?></p>
            <small>Every order on this account</small>
        </div>
        <div class="stat-card">
            <h4>In progress</h4>
            <p><?php echo $inProgress; ?></p>
            <small>Paid, being prepared or on the way</small>
        </div>
        <div class="stat-card">
            <h4>Delivered</h4>
            <p><?php echo $delivered; ?></p>
            <small>Handed over to you</small>
        </div>
        <div class="stat-card">
            <h4>Total spent</h4>
            <p><?php echo store_price($totalSpent); ?></p>
            <small>Paid orders only</small>
        </div>
    </section>

    <?php if ($myHolds): ?>
    <section class="card hold-list">
        <h2><?php echo store_icon('lock', 20); ?> Cars on hold for you</h2>
        <?php foreach ($myHolds as $hcar): ?>
            <div class="hold-row">
                <div><strong><?php echo h(trim($hcar['year'] . ' ' . $hcar['brand'] . ' ' . $hcar['model'] . ' ' . $hcar['trim_level'])); ?></strong>
                    <small class="muted">Held for <?php echo h(store_time_left($hcar['expires_at'])); ?> more · <?php echo store_price($hcar['price']); ?></small></div>
                <a class="btn btn-primary btn-sm" href="../car-details.php?id=<?php echo (int)$hcar['car_id']; ?>">View &amp; buy</a>
            </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <section class="card">
        <h2>Order history</h2>
        <?php if (empty($orders)): ?>
            <p>You haven't placed any orders yet.</p>
            <a class="btn btn-primary" href="../cars.php">Browse cars</a>
        <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead>
                <tr>
                    <th>Order #</th>
                    <th>Car</th>
                    <th>Status</th>
                    <th>Total</th>
                    <th>Date</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($orders as $o): ?>
                    <tr>
                        <td>#<?php echo (int)$o['order_id']; ?></td>
                        <td><?php echo h($o['cars'] ?: '–'); ?></td>
                        <td><?php echo store_order_badge($o); ?></td>
                        <td><?php echo store_price($o['total_amount']); ?></td>
                        <td><?php echo h(date('j M Y', strtotime($o['created_at']))); ?></td>
                        <td><a href="order_details.php?id=<?php echo (int)$o['order_id']; ?>">View</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

<?php store_footer(); ?>
