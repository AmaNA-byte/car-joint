<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/test_drives.php';

// Status changes: confirm / complete / cancel
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['booking_id'], $_POST['status'])) {
    if (isset(TD_STATUSES[$_POST['status']])) {
        $stmt = $db->prepare("UPDATE test_drives SET status = :s WHERE booking_id = :id");
        $stmt->execute([':s' => $_POST['status'], ':id' => (int)$_POST['booking_id']]);
    }
    header('Location: test-drives.php?' . http_build_query(array_intersect_key($_GET, ['view' => 1, 'q' => 1])));
    exit;
}

$views = [
    'upcoming' => 'Upcoming',
    'pending'  => 'Needs confirming',
    'past'     => 'Past',
    'all'      => 'All',
];
$view = isset($views[$_GET['view'] ?? '']) ? $_GET['view'] : 'upcoming';
$search = trim($_GET['q'] ?? '');
$today = td_now()->format('Y-m-d');

$where = '1=1';
$params = [];
if ($view === 'upcoming') { $where .= " AND td.drive_date >= :today AND td.status IN ('pending','confirmed')"; $params[':today'] = $today; }
if ($view === 'pending')  { $where .= " AND td.status = 'pending' AND td.drive_date >= :today"; $params[':today'] = $today; }
if ($view === 'past')     { $where .= " AND (td.drive_date < :today OR td.status IN ('completed','cancelled'))"; $params[':today'] = $today; }
if ($search !== '') {
    $where .= " AND (td.full_name LIKE :q1 OR td.email LIKE :q2 OR td.phone LIKE :q3 OR c.brand LIKE :q4 OR c.model LIKE :q5 OR td.address LIKE :q6)";
    $params[':q1'] = $params[':q2'] = $params[':q3'] = $params[':q4'] = $params[':q5'] = $params[':q6'] = "%{$search}%";
}
$order = $view === 'past' || $view === 'all' ? 'td.drive_date DESC, td.drive_time DESC' : 'td.drive_date ASC, td.drive_time ASC';

$stmt = $db->prepare("
    SELECT td.*, c.brand, c.model, c.trim_level, c.year
    FROM test_drives td
    JOIN cars c ON c.car_id = td.car_id
    WHERE {$where}
    ORDER BY {$order}
    LIMIT 300
");
$stmt->execute($params);
$bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
$thumbs = store_car_thumbs($db, array_column($bookings, 'car_id'));

$pendingCount = (int)$db->query("SELECT COUNT(*) FROM test_drives WHERE status = 'pending' AND drive_date >= " . $db->quote($today))->fetchColumn();
$todayCount   = (int)$db->query("SELECT COUNT(*) FROM test_drives WHERE status IN ('pending','confirmed') AND drive_date = " . $db->quote($today))->fetchColumn();

admin_header('Test drives', 'testdrives');
?>

<div class="page-head">
    <div>
        <h1 class="page-title">Test drives</h1>
        <p class="page-subtitle">Bookings from customers. Call them to confirm, then mark the drive as completed afterwards.</p>
    </div>
</div>

<section class="stats-grid">
    <a class="stat-card" href="test-drives.php?view=pending" style="color:inherit;"><h4>Needs confirming</h4><p><?php echo $pendingCount; ?></p><small>New bookings waiting for a call</small></a>
    <div class="stat-card"><h4>Today</h4><p><?php echo $todayCount; ?></p><small><?php echo store_e(td_now()->format('D j M')); ?></small></div>
</section>

<div class="pills">
    <?php foreach ($views as $key => $label): ?>
        <a class="pill<?php echo $view === $key ? ' active' : ''; ?>" href="test-drives.php?view=<?php echo $key; ?>"><?php echo store_e($label); ?><?php echo $key === 'pending' && $pendingCount ? " ({$pendingCount})" : ''; ?></a>
    <?php endforeach; ?>
</div>

<form class="admin-search" method="get">
    <input type="hidden" name="view" value="<?php echo store_e($view); ?>">
    <input type="search" name="q" value="<?php echo store_e($search); ?>" placeholder="Search name, phone, email, car or address">
    <button class="btn btn-secondary" type="submit"><?php echo store_icon('search', 16); ?> Search</button>
</form>

<?php if (empty($bookings)): ?>
    <?php store_empty('calendar', 'No test drives here', $view === 'upcoming' ? 'New bookings will show up here as soon as customers make them.' : 'Try another tab or search.'); ?>
<?php else: ?>
    <div class="card" style="padding:0;">
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th style="padding-left:1.2rem;">When</th>
                    <th>Car</th>
                    <th>Customer</th>
                    <th>Where</th>
                    <th>Status</th>
                    <th style="text-align:right;padding-right:1.2rem;">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($bookings as $b): $img = $thumbs[(int)$b['car_id']] ?? null; ?>
                    <tr>
                        <td style="padding-left:1.2rem;white-space:nowrap;">
                            <strong><?php echo store_e(date('D j M', strtotime($b['drive_date']))); ?></strong><br>
                            <span class="muted small"><?php echo store_e(date('g:i a', strtotime($b['drive_time']))); ?> · <?php echo td_ref((int)$b['booking_id']); ?></span>
                        </td>
                        <td>
                            <a class="inv-car" href="edit-car.php?id=<?php echo (int)$b['car_id']; ?>">
                                <span class="inv-thumb"><?php if ($img): ?><img src="<?php echo store_e(store_img_src($img)); ?>" alt=""><?php else: ?><?php echo store_icon('car', 20); ?><?php endif; ?></span>
                                <span><strong><?php echo store_e(store_car_title($b, false)); ?></strong><small class="muted"><?php echo (int)$b['year']; ?></small></span>
                            </a>
                        </td>
                        <td>
                            <strong><?php echo store_e($b['full_name']); ?></strong><br>
                            <a class="small" href="tel:<?php echo store_e($b['phone']); ?>"><?php echo store_e($b['phone']); ?></a><br>
                            <a class="small muted" href="mailto:<?php echo store_e($b['email']); ?>"><?php echo store_e($b['email']); ?></a>
                            <?php if (!empty($b['notes'])): ?>
                                <div class="small muted" style="margin-top:0.3rem;max-width:240px;">“<?php echo store_e($b['notes']); ?>”</div>
                            <?php endif; ?>
                        </td>
                        <td class="small" style="max-width:200px;">
                            <?php if ($b['location'] === 'home'): ?>
                                <strong>Customer's address</strong><br><span class="muted"><?php echo store_e($b['address']); ?></span>
                            <?php else: ?>
                                Showroom
                            <?php endif; ?>
                        </td>
                        <td><?php echo td_status_badge($b['status']); ?></td>
                        <td style="padding-right:1.2rem;">
                            <form method="post" class="row-actions">
                                <input type="hidden" name="booking_id" value="<?php echo (int)$b['booking_id']; ?>">
                                <?php if ($b['status'] === 'pending'): ?>
                                    <button class="btn btn-primary btn-sm" name="status" value="confirmed">Confirm</button>
                                <?php endif; ?>
                                <?php if ($b['status'] === 'confirmed'): ?>
                                    <button class="btn btn-secondary btn-sm" name="status" value="completed">Mark done</button>
                                <?php endif; ?>
                                <?php if (in_array($b['status'], ['pending', 'confirmed'], true)): ?>
                                    <button class="btn btn-danger btn-sm" name="status" value="cancelled" data-confirm="Cancel this test drive?">Cancel</button>
                                <?php endif; ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php admin_footer(); ?>
