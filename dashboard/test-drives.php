<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Customer's own test drive bookings.
require_once __DIR__ . '/../includes/store.php';
require_once __DIR__ . '/../includes/test_drives.php';

if (!store_is_logged_in()) {
    header('Location: ../login.php');
    exit;
}

$db = store_db();
$userId = (int)$_SESSION['user_id'];

// Customers can cancel their own upcoming bookings
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel'])) {
    $stmt = $db->prepare("
        UPDATE test_drives SET status = 'cancelled'
        WHERE booking_id = :id AND user_id = :uid AND status IN ('pending','confirmed')
    ");
    $stmt->execute([':id' => (int)$_POST['cancel'], ':uid' => $userId]);
    header('Location: test-drives.php?cancelled=1');
    exit;
}

$stmt = $db->prepare("
    SELECT td.*, c.brand, c.model, c.trim_level, c.year
    FROM test_drives td JOIN cars c ON c.car_id = td.car_id
    WHERE td.user_id = :uid
    ORDER BY td.drive_date DESC, td.drive_time DESC
");
$stmt->execute([':uid' => $userId]);
$bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
$thumbs = store_car_thumbs($db, array_column($bookings, 'car_id'));
$today = td_now()->format('Y-m-d');

store_header('My test drives', 'testdrives-mine', ['body_class' => 'account']);
?>

<?php store_account_tabs('testdrives'); ?>
<div class="page-head">
    <div>
        <h1 class="page-title">My test drives</h1>
        <p class="page-subtitle">Your test drive bookings. We'll call you to confirm each one.</p>
    </div>
    <a class="btn btn-primary" href="../book-test-drive.php"><?php echo store_icon('calendar', 16); ?> Book a test drive</a>
</div>

<?php if (!empty($_GET['cancelled'])): ?>
    <div class="alert alert-success">Your test drive has been cancelled.</div>
<?php endif; ?>

<?php if (empty($bookings)): ?>
    <?php store_empty('calendar', 'No test drives yet', 'Try before you buy — book a free test drive at our showroom or at your home.', 'book-test-drive.php', 'Book a test drive'); ?>
<?php else: ?>
    <div class="cart-list">
        <?php foreach ($bookings as $b): $img = $thumbs[(int)$b['car_id']] ?? null;
            $canCancel = in_array($b['status'], ['pending', 'confirmed'], true) && $b['drive_date'] >= $today; ?>
            <div class="cart-item">
                <a class="cart-thumb" href="../car-details.php?id=<?php echo (int)$b['car_id']; ?>">
                    <?php if ($img): ?><img src="<?php echo store_e(store_img_src($img)); ?>" alt=""><?php else: ?><?php echo store_icon('car', 30); ?><?php endif; ?>
                </a>
                <div class="cart-info">
                    <h3><a href="../car-details.php?id=<?php echo (int)$b['car_id']; ?>"><?php echo store_e(store_car_title($b)); ?></a></h3>
                    <div class="muted"><?php echo store_icon('calendar', 14); ?> <?php echo store_e(td_when($b['drive_date'], $b['drive_time'])); ?></div>
                    <div class="muted small"><?php echo $b['location'] === 'home' ? 'At ' . store_e($b['address']) : 'At our showroom'; ?> · <?php echo td_ref((int)$b['booking_id']); ?></div>
                </div>
                <div class="cart-side">
                    <?php echo td_status_badge($b['status']); ?>
                    <?php if ($canCancel): ?>
                        <form method="post" data-confirm="Cancel this test drive?">
                            <input type="hidden" name="cancel" value="<?php echo (int)$b['booking_id']; ?>">
                            <button class="btn btn-danger btn-sm" type="submit">Cancel</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php store_footer(); ?>
