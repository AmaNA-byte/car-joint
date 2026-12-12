<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin auth + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

$rows = function (string $sql) use ($db): array {
    try { return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) { error_log('reports: ' . $e->getMessage()); return []; }
};
$short = fn(float $v) => '₵' . ($v >= 1000000 ? round($v / 1000000, 1) . 'M' : ($v >= 1000 ? round($v / 1000) . 'k' : number_format($v)));

// Revenue and orders for the last 12 months (empty months included)
$months = [];
for ($i = 11; $i >= 0; $i--) $months[date('Y-m', strtotime("first day of -$i month"))] = ['orders' => 0, 'revenue' => 0.0];
foreach ($rows("SELECT DATE_FORMAT(created_at, '%Y-%m') ym, COUNT(*) n, SUM(total_amount) total FROM orders
                WHERE order_status NOT IN ('cancelled','refunded','pending_payment','pending') AND created_at >= DATE_FORMAT(CURDATE() - INTERVAL 11 MONTH, '%Y-%m-01')
                GROUP BY ym") as $r) {
    if (isset($months[$r['ym']])) $months[$r['ym']] = ['orders' => (int)$r['n'], 'revenue' => (float)$r['total']];
}
$revChart = [];
foreach ($months as $ym => $m) $revChart[] = [date('M', strtotime($ym . '-01')), $m['revenue'], $m['revenue'] ? $short($m['revenue']) : '–'];
$yearRevenue = array_sum(array_column($months, 'revenue'));
$yearOrders  = array_sum(array_column($months, 'orders'));

// Orders by status
$statusRows = [];
foreach ($rows("SELECT order_status s, COUNT(*) n FROM orders GROUP BY s ORDER BY n DESC") as $r) {
    $statusRows[] = [store_label($r['s']), (int)$r['n'], (string)(int)$r['n']];
}

// Best sellers
$topModels = [];
foreach ($rows("SELECT c.brand, c.model, COUNT(*) units, COALESCE(SUM(oi.subtotal),0) revenue
                FROM order_items oi JOIN cars c ON c.car_id = oi.item_id
                WHERE oi.item_type = 'car' GROUP BY c.brand, c.model ORDER BY revenue DESC LIMIT 8") as $r) {
    $topModels[] = [$r['brand'] . ' ' . $r['model'], (float)$r['revenue'], $short((float)$r['revenue']) . ' · ' . (int)$r['units'] . ' sold'];
}

// What customers are interested in: saved cars and test drive bookings
$mostSaved = [];
foreach ($rows("SELECT c.brand, c.model, COUNT(*) n FROM favourites f JOIN cars c ON c.car_id = f.car_id GROUP BY c.brand, c.model ORDER BY n DESC LIMIT 8") as $r) {
    $mostSaved[] = [$r['brand'] . ' ' . $r['model'], (int)$r['n'], (int)$r['n'] . ' saves'];
}
$mostDriven = [];
foreach ($rows("SELECT c.brand, c.model, COUNT(*) n FROM test_drives t JOIN cars c ON c.car_id = t.car_id GROUP BY c.brand, c.model ORDER BY n DESC LIMIT 8") as $r) {
    $mostDriven[] = [$r['brand'] . ' ' . $r['model'], (int)$r['n'], (int)$r['n'] . ' bookings'];
}

// Stock: by body type and by price band
$byType = [];
foreach ($rows("SELECT body_type, COUNT(*) n, SUM(price) v FROM cars WHERE status = 'available' AND approval_status = 'approved' GROUP BY body_type ORDER BY n DESC") as $r) {
    $byType[] = [store_label($r['body_type']), (int)$r['n'], (int)$r['n'] . ' · ' . $short((float)$r['v'])];
}
$bands = ['Under ₵500k' => [0, 500000], '₵500k – ₵1M' => [500000, 1000000], '₵1M – ₵2M' => [1000000, 2000000], 'Over ₵2M' => [2000000, PHP_INT_MAX]];
$byBand = [];
foreach ($bands as $label => [$lo, $hi]) {
    $n = (int)($rows("SELECT COUNT(*) n FROM cars WHERE status = 'available' AND approval_status = 'approved' AND price >= $lo AND price < $hi")[0]['n'] ?? 0);
    $byBand[] = [$label, $n, $n . ' cars'];
}

admin_header('Reports', 'reports');
?>

<div class="page-head">
    <div>
        <h1 class="page-title">Reports</h1>
        <p class="page-subtitle">Sales, customer interest and stock at a glance. Revenue counts paid orders only (not cancelled, refunded or unpaid).</p>
    </div>
</div>

<section class="kpis kpis-3">
    <div class="kpi"><span class="kpi-icon"><?php echo store_icon('wallet', 20); ?></span><small>Revenue, last 12 months</small><strong><?php echo store_price($yearRevenue); ?></strong><span class="kpi-sub"><?php echo $yearOrders; ?> paid orders</span></div>
    <div class="kpi"><span class="kpi-icon"><?php echo store_icon('box', 20); ?></span><small>Average order</small><strong><?php echo store_price($yearOrders ? $yearRevenue / $yearOrders : 0); ?></strong><span class="kpi-sub">Last 12 months</span></div>
    <div class="kpi"><span class="kpi-icon"><?php echo store_icon('heart', 20); ?></span><small>Cars saved by customers</small><strong><?php echo array_sum(array_column($mostSaved, 1)); ?></strong><span class="kpi-sub">Across all accounts</span></div>
</section>

<section class="card">
    <div class="card-head"><h2>Revenue by month</h2></div>
    <?php admin_bar_chart($revChart, 'No paid orders in the last 12 months.'); ?>
</section>

<div class="dash-grid">
    <section class="card"><div class="card-head"><h2>Best-selling models</h2></div><?php admin_hbars($topModels, 'No sales yet.'); ?></section>
    <section class="card"><div class="card-head"><h2>Orders by status</h2></div><?php admin_hbars($statusRows, 'No orders yet.'); ?></section>
</div>

<div class="dash-grid">
    <section class="card"><div class="card-head"><h2>Most saved cars</h2></div><?php admin_hbars($mostSaved, 'Nobody has saved a car to an account yet.'); ?></section>
    <section class="card"><div class="card-head"><h2>Most test-driven</h2></div><?php admin_hbars($mostDriven, 'No test drives booked yet.'); ?></section>
</div>

<div class="dash-grid">
    <section class="card"><div class="card-head"><h2>Stock by body type</h2></div><?php admin_hbars($byType, 'No cars for sale.'); ?></section>
    <section class="card"><div class="card-head"><h2>Stock by price</h2></div><?php admin_hbars($byBand, 'No cars for sale.'); ?></section>
</div>

<?php admin_footer(); ?>
