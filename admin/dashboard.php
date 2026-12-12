<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php';
require_once __DIR__ . '/../includes/admin_layout.php';

// ---------- Numbers ----------
$q = function (string $sql, $default = 0) use ($db) {
    try { return $db->query($sql)->fetchColumn(); } catch (Exception $e) { return $default; }
};
$carsForSale   = (int)$q("SELECT COUNT(*) FROM cars WHERE status = 'available' AND approval_status = 'approved'");
$carsSold      = (int)$q("SELECT COUNT(*) FROM cars WHERE status = 'sold'");
$stockValue    = (float)$q("SELECT COALESCE(SUM(price),0) FROM cars WHERE status = 'available' AND approval_status = 'approved'");
$totalOrders   = (int)$q("SELECT COUNT(*) FROM orders");
$revenueAll    = (float)$q("SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE order_status NOT IN ('cancelled','refunded','pending_payment','pending')");
$revenueMonth  = (float)$q("SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE order_status NOT IN ('cancelled','refunded','pending_payment','pending') AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$customers     = (int)$q("SELECT COUNT(*) FROM users WHERE role <> 'admin'");
$newCustomers  = (int)$q("SELECT COUNT(*) FROM users WHERE role <> 'admin' AND created_at >= CURDATE() - INTERVAL 30 DAY");

// Things waiting for someone
$toShip      = (int)$q("SELECT COUNT(*) FROM orders WHERE order_status IN ('paid','processing','pending')");
$unpaid      = (int)$q("SELECT COUNT(*) FROM orders WHERE order_status = 'pending_payment'");
$tdToConfirm = (int)$q("SELECT COUNT(*) FROM test_drives WHERE status = 'pending' AND drive_date >= CURDATE()");
$tdToday     = (int)$q("SELECT COUNT(*) FROM test_drives WHERE status IN ('pending','confirmed') AND drive_date = CURDATE()");
$newMessages = (int)$q("SELECT COUNT(*) FROM contact_messages WHERE status = 'new'");
$newTradeIns = (int)$q("SELECT COUNT(*) FROM trade_ins WHERE status = 'new'");
$activeHolds = (int)$q("SELECT COUNT(*) FROM reservations WHERE status = 'active' AND expires_at > NOW()");

// Revenue for the last 6 months (including months with nothing)
$months = [];
for ($i = 5; $i >= 0; $i--) $months[date('Y-m', strtotime("first day of -$i month"))] = 0.0;
try {
    foreach ($db->query("SELECT DATE_FORMAT(created_at, '%Y-%m') ym, SUM(total_amount) total FROM orders
                         WHERE order_status NOT IN ('cancelled','refunded','pending_payment','pending') AND created_at >= DATE_FORMAT(CURDATE() - INTERVAL 5 MONTH, '%Y-%m-01')
                         GROUP BY ym") as $r) {
        if (isset($months[$r['ym']])) $months[$r['ym']] = (float)$r['total'];
    }
} catch (Exception $e) {}
$chart = [];
foreach ($months as $ym => $v) $chart[] = [date('M', strtotime($ym . '-01')), $v, $v ? '₵' . ($v >= 1000000 ? round($v / 1000000, 1) . 'M' : round($v / 1000) . 'k') : '–'];

// Stock by brand
$byBrand = [];
try {
    foreach ($db->query("SELECT brand, COUNT(*) n FROM cars WHERE status = 'available' AND approval_status = 'approved' GROUP BY brand ORDER BY n DESC") as $r) {
        $byBrand[] = [$r['brand'], (int)$r['n'], (int)$r['n'] . ' cars'];
    }
} catch (Exception $e) {}

// Recent orders with the buyer's name
$recentOrders = [];
try {
    $recentOrders = $db->query("
        SELECT o.order_id, o.total_amount, o.order_status, o.created_at, u.first_name, u.last_name, u.email
        FROM orders o LEFT JOIN users u ON u.user_id = o.buyer_id
        ORDER BY o.created_at DESC LIMIT 6
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Upcoming test drives
$upcomingTd = [];
try {
    $upcomingTd = $db->query("
        SELECT t.booking_id, t.full_name, t.drive_date, t.drive_time, t.status, c.brand, c.model, c.trim_level
        FROM test_drives t LEFT JOIN cars c ON c.car_id = t.car_id
        WHERE t.status IN ('pending','confirmed') AND t.drive_date >= CURDATE()
        ORDER BY t.drive_date, t.drive_time LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Latest admin activity
$activity = [];
try {
    $activity = $db->query("SELECT user_email, action, page, created_at FROM admin_audit_log ORDER BY log_id DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$attention = array_filter([
    ['box',      $toShip,      $toShip === 1 ? 'paid order to process' : 'paid orders to process', 'orders.php?status=paid'],
    ['calendar', $tdToConfirm, $tdToConfirm === 1 ? 'test drive to confirm' : 'test drives to confirm', 'test-drives.php?view=pending'],
    ['mail',     $newMessages, $newMessages === 1 ? 'new message' : 'new messages', 'messages.php'],
    ['compare',  $newTradeIns, $newTradeIns === 1 ? 'trade-in waiting for an offer' : 'trade-ins waiting for an offer', 'trade-ins.php'],
    ['lock',     $activeHolds, $activeHolds === 1 ? 'car on hold, call the customer' : 'cars on hold, call the customers', 'reservations.php'],
    ['wallet',   $unpaid,      $unpaid === 1 ? 'order waiting for payment' : 'orders waiting for payment', 'orders.php?status=pending_payment'],
], fn($a) => $a[1] > 0);

admin_header('Dashboard', 'dashboard');
?>

<div class="page-head">
    <div>
        <h1 class="page-title"><?php echo $greeting; ?>, <?php echo store_e($_SESSION['first_name'] ?? 'there'); ?></h1>
        <p class="page-subtitle"><?php echo date('l j F Y'); ?> · Here's what's happening at <?php echo store_e(STORE_NAME); ?>.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-secondary" href="../index.php" target="_blank"><?php echo store_icon('store', 16); ?> View shop</a>
        <a class="btn btn-primary" href="add-car.php"><?php echo store_icon('plus', 16); ?> Add a car</a>
    </div>
</div>

<section class="attention<?php echo $attention ? '' : ' is-clear'; ?>">
    <?php if (!$attention): ?>
        <span class="attention-ok"><?php echo store_icon('check', 18); ?></span>
        <div><strong>All caught up.</strong> <span class="muted">No orders, test drives or messages are waiting for you.</span></div>
    <?php else: ?>
        <span class="attention-title">Needs your attention</span>
        <?php foreach ($attention as [$icon, $n, $label, $href]): ?>
            <a class="attention-item" href="<?php echo store_e($href); ?>"><?php echo store_icon($icon, 18); ?><strong><?php echo $n; ?></strong> <?php echo store_e($label); ?> <?php echo store_icon('arrow', 14); ?></a>
        <?php endforeach; ?>
    <?php endif; ?>
</section>

<section class="kpis">
    <a class="kpi" href="reports.php">
        <span class="kpi-icon"><?php echo store_icon('wallet', 20); ?></span>
        <small>Revenue this month</small>
        <strong><?php echo store_price($revenueMonth); ?></strong>
        <span class="kpi-sub"><?php echo store_price($revenueAll); ?> all time</span>
    </a>
    <a class="kpi" href="orders.php">
        <span class="kpi-icon"><?php echo store_icon('box', 20); ?></span>
        <small>Orders</small>
        <strong><?php echo $totalOrders; ?></strong>
        <span class="kpi-sub"><?php echo $toShip; ?> to process · <?php echo $unpaid; ?> unpaid</span>
    </a>
    <a class="kpi" href="cars.php?status=available">
        <span class="kpi-icon"><?php echo store_icon('car', 20); ?></span>
        <small>Cars for sale</small>
        <strong><?php echo $carsForSale; ?></strong>
        <span class="kpi-sub">Worth <?php echo store_price($stockValue); ?> · <?php echo $carsSold; ?> sold</span>
    </a>
    <a class="kpi" href="users.php">
        <span class="kpi-icon"><?php echo store_icon('users', 20); ?></span>
        <small>Customers</small>
        <strong><?php echo $customers; ?></strong>
        <span class="kpi-sub">+<?php echo $newCustomers; ?> in the last 30 days</span>
    </a>
</section>

<div class="dash-grid">
    <section class="card">
        <div class="card-head"><h2>Revenue, last 6 months</h2><a href="reports.php">Reports <?php echo store_icon('arrow', 14); ?></a></div>
        <?php admin_bar_chart($chart, 'No sales yet.'); ?>
    </section>
    <section class="card">
        <div class="card-head"><h2>Stock by brand</h2><a href="cars.php">All cars <?php echo store_icon('arrow', 14); ?></a></div>
        <?php admin_hbars($byBrand, 'No cars for sale.'); ?>
    </section>
</div>

<div class="dash-grid">
    <section class="card">
        <div class="card-head"><h2>Recent orders</h2><a href="orders.php">All orders <?php echo store_icon('arrow', 14); ?></a></div>
        <?php if (!$recentOrders): ?>
            <p class="muted">No orders yet.</p>
        <?php else: ?>
            <ul class="row-list">
                <?php foreach ($recentOrders as $o): $name = trim(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '')) ?: 'Customer'; ?>
                    <li>
                        <a href="order-view.php?id=<?php echo (int)$o['order_id']; ?>">
                            <span class="avatar avatar-sm"><?php echo store_e(strtoupper(mb_substr($name, 0, 1))); ?></span>
                            <span class="row-main"><strong><?php echo store_e($name); ?></strong><small>Order #<?php echo (int)$o['order_id']; ?> · <?php echo store_e(admin_date($o['created_at'])); ?></small></span>
                            <span class="row-end"><strong><?php echo store_price($o['total_amount']); ?></strong><?php echo store_status_badge($o['order_status']); ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-head"><h2>Upcoming test drives</h2><a href="test-drives.php">All <?php echo store_icon('arrow', 14); ?></a></div>
        <?php if (!$upcomingTd): ?>
            <p class="muted">No test drives booked<?php echo $tdToday ? '' : ' for the coming days'; ?>.</p>
        <?php else: ?>
            <ul class="row-list">
                <?php foreach ($upcomingTd as $t): ?>
                    <li>
                        <a href="test-drives.php">
                            <span class="date-chip"><small><?php echo date('M', strtotime($t['drive_date'])); ?></small><strong><?php echo date('j', strtotime($t['drive_date'])); ?></strong></span>
                            <span class="row-main"><strong><?php echo store_e($t['full_name']); ?></strong><small><?php echo store_e(trim($t['brand'] . ' ' . $t['model'] . ' ' . $t['trim_level'])); ?> · <?php echo store_e(substr((string)$t['drive_time'], 0, 5)); ?></small></span>
                            <span class="row-end"><?php echo store_status_badge($t['status']); ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php if ($activity): ?>
<section class="card">
    <div class="card-head"><h2>Recent admin activity</h2><a href="audit-log.php">Audit log <?php echo store_icon('arrow', 14); ?></a></div>
    <ul class="activity">
        <?php foreach ($activity as $a): ?>
            <li><span class="activity-dot"></span><span><strong><?php echo store_e($a['user_email']); ?></strong> · <?php echo store_e($a['action']); ?> <small class="muted">on <?php echo store_e(strtok($a['page'], '?')); ?> · <?php echo store_e(admin_date($a['created_at'])); ?></small></span></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php admin_footer(); ?>
