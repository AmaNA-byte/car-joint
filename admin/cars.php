<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

// Quick status change from the list (mark sold / put back on sale / hide)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['car_id'], $_POST['status'])) {
    $newStatus = $_POST['status'];
    if (isset(ADMIN_STATUSES[$newStatus])) {
        $stmt = $db->prepare("UPDATE cars SET status = :st, approval_status = 'approved' WHERE car_id = :id");
        $stmt->execute([':st' => $newStatus, ':id' => (int)$_POST['car_id']]);
    }
    header('Location: cars.php?' . http_build_query(array_diff_key($_GET, ['added' => 1])));
    exit;
}

$statusFilter = isset(ADMIN_STATUSES[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$search       = trim($_GET['q'] ?? '');

$counts = ['all' => 0, 'available' => 0, 'sold' => 0, 'removed' => 0];
foreach ($db->query("SELECT status, COUNT(*) AS n FROM cars WHERE status <> 'pending' GROUP BY status") as $row) {
    $counts[$row['status']] = (int)$row['n'];
    $counts['all'] += (int)$row['n'];
}

$sql = "SELECT car_id, brand, model, trim_level, year, price, mileage, `condition`, body_type, status, created_at
        FROM cars
        WHERE status <> 'pending'";
$params = [];
if ($statusFilter !== '') {
    $sql .= " AND status = :status";
    $params[':status'] = $statusFilter;
}
if ($search !== '') {
    $sql .= " AND (CONCAT_WS(' ', brand, model, trim_level) LIKE :q1 OR CONCAT_WS(' ', year, brand, model, trim_level) LIKE :q2)";
    $params[':q1'] = $params[':q2'] = "%{$search}%";
}
$sql .= " ORDER BY created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$cars = $stmt->fetchAll(PDO::FETCH_ASSOC);
$thumbs = store_car_thumbs($db, array_column($cars, 'car_id'));

$statusTone = ['available' => 'badge-ok', 'sold' => 'badge-danger', 'removed' => ''];

admin_header('Cars', 'cars');
?>

<div class="page-head">
    <div>
        <h1 class="page-title">Cars</h1>
        <p class="page-subtitle">Everything in your inventory. Only cars marked “For sale” show in the shop.</p>
    </div>
    <a class="btn btn-primary" href="add-car.php"><?php echo store_icon('plus', 16); ?> Add a car</a>
</div>

<?php if (!empty($_GET['added'])): ?>
    <div class="alert alert-success">Car added and now live in the shop. <a href="../car-details.php?id=<?php echo (int)$_GET['added']; ?>" target="_blank">View it</a></div>
<?php endif; ?>

<div class="pills">
    <a class="pill<?php echo $statusFilter === '' ? ' active' : ''; ?>" href="cars.php">All (<?php echo $counts['all']; ?>)</a>
    <?php foreach (ADMIN_STATUSES as $key => $label): ?>
        <a class="pill<?php echo $statusFilter === $key ? ' active' : ''; ?>" href="cars.php?status=<?php echo $key; ?>"><?php echo store_e($label); ?> (<?php echo $counts[$key] ?? 0; ?>)</a>
    <?php endforeach; ?>
</div>

<form class="admin-search" method="get">
    <?php if ($statusFilter): ?><input type="hidden" name="status" value="<?php echo store_e($statusFilter); ?>"><?php endif; ?>
    <input type="search" name="q" value="<?php echo store_e($search); ?>" placeholder="Search brand or model">
    <button class="btn btn-secondary" type="submit"><?php echo store_icon('search', 16); ?> Search</button>
</form>

<?php if (empty($cars)): ?>
    <?php if ($search !== '' || $statusFilter !== ''): ?>
        <?php store_empty('search', 'No cars found', 'Try a different search or filter.', 'admin/cars.php', 'Show all cars'); ?>
    <?php else: ?>
        <?php store_empty('car', 'No cars yet', 'Add your first car and it will appear in the shop straight away.', 'admin/add-car.php', 'Add a car'); ?>
    <?php endif; ?>
<?php else: ?>
    <div class="card" style="padding:0;">
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th style="padding-left:1.2rem;">Car</th>
                    <th>Price</th>
                    <th>Details</th>
                    <th>Status</th>
                    <th>Added</th>
                    <th style="text-align:right;padding-right:1.2rem;">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($cars as $c): ?>
                    <?php $img = $thumbs[(int)$c['car_id']] ?? null; ?>
                    <tr>
                        <td style="padding-left:1.2rem;">
                            <a class="inv-car" href="edit-car.php?id=<?php echo (int)$c['car_id']; ?>">
                                <span class="inv-thumb">
                                    <?php if ($img): ?><img src="<?php echo store_e(store_img_src($img)); ?>" alt=""><?php else: ?><?php echo store_icon('car', 20); ?><?php endif; ?>
                                </span>
                                <span>
                                    <strong><?php echo store_e(store_car_title($c, false)); ?></strong>
                                    <small class="muted"><?php echo (int)$c['year']; ?> · #<?php echo (int)$c['car_id']; ?></small>
                                </span>
                            </a>
                        </td>
                        <td><strong><?php echo store_price($c['price']); ?></strong></td>
                        <td class="muted small"><?php echo store_e(store_label($c['condition']) . ' · ' . store_label($c['body_type'])); ?><?php echo $c['mileage'] !== null ? ' · ' . number_format((int)$c['mileage']) . ' km' : ''; ?></td>
                        <td><span class="badge <?php echo $statusTone[$c['status']] ?? ''; ?>"><?php echo store_e(ADMIN_STATUSES[$c['status']] ?? $c['status']); ?></span></td>
                        <td class="muted small"><?php echo store_e(date('j M Y', strtotime($c['created_at']))); ?></td>
                        <td style="padding-right:1.2rem;">
                            <div class="row-actions">
                                <a class="btn btn-secondary btn-sm" href="edit-car.php?id=<?php echo (int)$c['car_id']; ?>">Edit</a>
                                <form method="post">
                                    <input type="hidden" name="car_id" value="<?php echo (int)$c['car_id']; ?>">
                                    <?php if ($c['status'] === 'available'): ?>
                                        <button class="btn btn-secondary btn-sm" name="status" value="sold" data-confirm="Mark this car as sold?">Mark sold</button>
                                    <?php else: ?>
                                        <button class="btn btn-secondary btn-sm" name="status" value="available">Put on sale</button>
                                    <?php endif; ?>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php admin_footer(); ?>
