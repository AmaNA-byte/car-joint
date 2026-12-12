<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Saved cars. GET shows them; POST (from assets/js/favourites.js, with the CSRF header) saves/unsaves.
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/favourites.php';

$db = store_db();
$userId = (int)($_SESSION['user_id'] ?? 0);

// ---------- Save / unsave (JSON) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    if (!$userId) { echo json_encode(['ok' => false, 'error' => 'login']); exit; }
    $in = json_decode(file_get_contents('php://input', false, null, 0, 20000), true) ?: [];
    $ids = array_slice(array_map('intval', (array)($in['ids'] ?? [])), 0, FAV_MAX);
    $action = (string)($in['action'] ?? '');
    try {
        if ($action === 'add' || $action === 'merge') fav_set($db, $userId, $ids, true);
        elseif ($action === 'remove')                 fav_set($db, $userId, $ids, false);
        echo json_encode(['ok' => true, 'ids' => fav_ids($db, $userId)]);
    } catch (Exception $e) {
        error_log('favourites: ' . $e->getMessage());
        echo json_encode(['ok' => false]);
    }
    exit;
}

// ---------- Page ----------
// Logged in: from the account. Guest: the browser sends its list as ?ids=1,2,3.
if ($userId) {
    $ids = fav_ids($db, $userId);
} else {
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))))), 0, FAV_MAX);
}

$cars = [];
if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT " . STORE_CAR_COLUMNS . " FROM cars c WHERE c.car_id IN ($in) AND c.approval_status = 'approved'");
    $stmt->execute($ids);
    $byId = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $byId[(int)$r['car_id']] = $r;
    foreach ($ids as $id) if (isset($byId[$id])) $cars[] = $byId[$id];   // keep the saved order
}
$thumbs = store_car_thumbs($db, array_column($cars, 'car_id'));
$forSale = array_values(array_filter($cars, fn($c) => $c['status'] === 'available'));
$sold    = array_values(array_filter($cars, fn($c) => $c['status'] !== 'available'));

store_header('Saved cars', 'favourites', $userId ? ['body_class' => 'account'] : []);
?>
<div data-fav-page data-guest="<?php echo $userId ? '0' : '1'; ?>" data-has-ids="<?php echo isset($_GET['ids']) ? '1' : '0'; ?>">

<?php if ($userId) store_account_tabs('saved'); ?>
<h1 class="page-title">Saved cars</h1>
<p class="page-subtitle">
    Cars you tapped <span class="fav-inline-heart" aria-hidden="true">♥</span> on. Come back any time to compare them, book a test drive or buy.
    <?php if (!$userId): ?><br><small class="muted">These are kept in this browser. <a href="login.php">Log in</a> or <a href="register.php">create an account</a> to keep them on any device.</small><?php endif; ?>
</p>

<?php if (!$cars): ?>
    <?php store_empty('car', 'No saved cars yet', 'Tap the heart on any car to save it here, so you can come back to it later.', 'cars.php', 'Browse cars'); ?>
<?php else: ?>
    <?php if (count($forSale) >= 2): ?>
        <div class="fav-actions">
            <a class="btn btn-secondary btn-sm" href="compare.php?ids=<?php echo implode(',', array_slice(array_map(fn($c) => (int)$c['car_id'], $forSale), 0, 3)); ?>"><?php echo store_icon('compare', 15); ?> Compare <?php echo min(3, count($forSale)); ?> of these</a>
        </div>
    <?php endif; ?>
    <?php if ($forSale): ?>
        <div class="product-grid" data-fav-grid>
            <?php foreach ($forSale as $car) store_car_card($car, $thumbs[(int)$car['car_id']] ?? null); ?>
        </div>
    <?php endif; ?>
    <?php if ($sold): ?>
        <h2 class="section-title" style="margin:2rem 0 0.4rem;">No longer available</h2>
        <p class="muted small" style="margin:0 0 1rem;">These have been sold. <a href="cars.php">See similar cars</a> or <a href="pages/contact.php">ask us</a> to find you one.</p>
        <div class="product-grid fav-sold" data-fav-grid>
            <?php foreach ($sold as $car) store_car_card($car, $thumbs[(int)$car['car_id']] ?? null); ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php store_footer(); ?>
