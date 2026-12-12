<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';
// Free holds customers have placed on cars. They end by themselves; you can also release one early.

if (($_POST['action'] ?? '') === 'release') {
    $db->prepare("UPDATE reservations SET status = 'cancelled' WHERE reservation_id = :id AND status = 'active'")->execute([':id' => (int)($_POST['reservation_id'] ?? 0)]);
    header('Location: reservations.php');
    exit;
}

$active = $past = [];
try {
    $sql = "SELECT r.*, u.first_name, u.last_name, u.email, u.phone_number, c.brand, c.model, c.trim_level, c.year, c.price,
                   (r.status = 'active' AND r.expires_at > NOW()) AS is_live
            FROM reservations r JOIN users u ON u.user_id = r.user_id JOIN cars c ON c.car_id = r.car_id
            ORDER BY is_live DESC, r.expires_at ASC LIMIT 200";
    foreach ($db->query($sql) as $r) { if ($r['is_live']) $active[] = $r; else $past[] = $r; }
} catch (Exception $e) { error_log('reservations: ' . $e->getMessage()); }

admin_header('Reservations', 'reservations');
?>
<h1 class="page-title">Reservations</h1>
<p class="page-subtitle">Cars customers are holding for free. Nobody else can buy a car while it's held. Holds end by themselves after <?php echo (int)store_setting('reserve_hours'); ?> hours. Call the customer to help them finish the purchase.</p>

<section class="card">
    <div class="card-head"><h2>Active holds (<?php echo count($active); ?>)</h2></div>
    <?php if (!$active): ?>
        <p class="muted">No cars are on hold right now.</p>
    <?php else: ?>
        <div class="table-wrap"><table>
            <thead><tr><th>Car</th><th>Customer</th><th>Time left</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($active as $r): ?>
                <tr>
                    <td><a href="../car-details.php?id=<?php echo (int)$r['car_id']; ?>" target="_blank"><strong><?php echo store_e(trim($r['year'] . ' ' . $r['brand'] . ' ' . $r['model'] . ' ' . $r['trim_level'])); ?></strong></a><br><small class="muted"><?php echo store_price($r['price']); ?></small></td>
                    <td><strong><?php echo store_e(trim($r['first_name'] . ' ' . $r['last_name'])); ?></strong><br><a class="small" href="mailto:<?php echo store_e($r['email']); ?>"><?php echo store_e($r['email']); ?></a><?php if ($r['phone_number']): ?> · <a class="small" href="tel:<?php echo store_e($r['phone_number']); ?>"><?php echo store_e($r['phone_number']); ?></a><?php endif; ?></td>
                    <td><strong><?php echo store_e(store_time_left($r['expires_at'])); ?></strong><br><small class="muted">until <?php echo store_e(admin_date($r['expires_at'])); ?></small></td>
                    <td class="num">
                        <form method="post" data-confirm="Release this hold? The car becomes available to everyone again.">
                            <input type="hidden" name="action" value="release"><input type="hidden" name="reservation_id" value="<?php echo (int)$r['reservation_id']; ?>">
                            <button class="btn btn-secondary btn-sm" type="submit">Release</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>

<?php if ($past): ?>
<section class="card">
    <div class="card-head"><h2>Recent holds</h2></div>
    <ul class="row-list">
        <?php foreach (array_slice($past, 0, 20) as $r):
            $state = $r['status'] === 'purchased' ? 'Bought' : ($r['status'] === 'cancelled' ? 'Cancelled' : 'Expired'); ?>
            <li><a href="../car-details.php?id=<?php echo (int)$r['car_id']; ?>" target="_blank">
                <span class="row-main"><strong><?php echo store_e(trim($r['brand'] . ' ' . $r['model'] . ' ' . $r['trim_level'])); ?></strong><small><?php echo store_e(trim($r['first_name'] . ' ' . $r['last_name'])); ?> · held <?php echo store_e(admin_date($r['created_at'])); ?></small></span>
                <span class="row-end"><?php echo store_status_badge($state); ?></span>
            </a></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
<?php admin_footer(); ?>
