<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// cart/index.php
require_once '../config/database.php';
require_once __DIR__ . '/../includes/store.php';
require_once '../config/session.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$currentUserId = (int)$_SESSION['user_id'];

$database = new Database();
$db = $database->getConnection();

function h($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

// Get or create cart
function getOrCreateCartId(PDO $db, int $userId): int {
    $stmt = $db->prepare("SELECT cart_id FROM shopping_cart WHERE user_id = :uid LIMIT 1");
    $stmt->execute([':uid' => $userId]);
    $cartId = $stmt->fetchColumn();
    if ($cartId) return (int)$cartId;

    $stmt = $db->prepare("INSERT INTO shopping_cart (user_id, created_at, updated_at)
                           VALUES (:uid, NOW(), NOW())");
    $stmt->execute([':uid' => $userId]);
    return (int)$db->lastInsertId();
}

$cartId = getOrCreateCartId($db, $currentUserId);

// Handle remove
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cart_item_id'])) {
    $cartItemId = (int)$_POST['cart_item_id'];
    $stmt = $db->prepare("DELETE FROM cart_items WHERE cart_item_id = :cid AND cart_id = :cart_id");
    $stmt->execute([':cid' => $cartItemId, ':cart_id' => $cartId]);

    header('Location: index.php');
    exit;
}

// Load cart items
$stmt = $db->prepare("
    SELECT cart_item_id, item_type, item_id, quantity
    FROM cart_items
    WHERE cart_id = :cart_id AND item_type = 'car'
");
$stmt->execute([':cart_id' => $cartId]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Resolve item details
$total = 0;
foreach ($items as &$item) {
    $item['title'] = '';
    $item['meta'] = '';
    $item['unit_price'] = 0;
    $item['subtotal'] = 0;

    $q = $db->prepare("SELECT brand, model, trim_level, year, price, color FROM cars WHERE car_id = :id");
    $q->execute([':id' => $item['item_id']]);
    if ($row = $q->fetch()) {
        $item['title'] = store_car_title($row);
        $item['meta'] = !empty($row['color']) ? ucfirst($row['color']) : '';
        $item['unit_price'] = (float)$row['price'];
    }

    $item['subtotal'] = $item['unit_price'];
    $total += $item['subtotal'];
}
unset($item);
?>
<?php
$cartThumbs = store_car_thumbs($db, array_column($items, 'item_id'));
store_header('My cart', 'cart');
?>

<div class="page-head">
    <div>
        <h1 class="page-title">My cart</h1>
        <p class="page-subtitle"><?php echo count($items); ?> <?php echo count($items) === 1 ? 'car' : 'cars'; ?> in your cart</p>
    </div>
    <a class="btn btn-secondary" href="../cars.php"><?php echo store_icon('back', 16); ?> Continue shopping</a>
</div>

<?php if (empty($items)): ?>
    <?php store_empty('cart', 'Your cart is empty', "When you find a car you like, add it to your cart and it'll show up here.", 'cars.php', 'Browse cars'); ?>
<?php else: ?>
    <div class="cart-grid">
        <div class="cart-list">
            <?php foreach ($items as $item): ?>
                <?php $img = $cartThumbs[(int)$item['item_id']] ?? null; ?>
                <div class="cart-item">
                    <a class="cart-thumb" href="../car-details.php?id=<?php echo (int)$item['item_id']; ?>">
                        <?php if ($img): ?>
                            <img src="<?php echo h(store_img_src($img)); ?>" alt="">
                        <?php else: ?>
                            <?php echo store_icon('car', 32); ?>
                        <?php endif; ?>
                    </a>
                    <div class="cart-info">
                        <h3><a href="../car-details.php?id=<?php echo (int)$item['item_id']; ?>"><?php echo h($item['title'] ?: 'Car no longer listed'); ?></a></h3>
                        <div class="muted"><?php echo h($item['meta']); ?></div>
                    </div>
                    <div class="cart-side">
                        <div class="price"><?php echo store_price($item['unit_price']); ?></div>
                        <form method="post">
                            <input type="hidden" name="cart_item_id" value="<?php echo (int)$item['cart_item_id']; ?>">
                            <button class="btn btn-danger btn-sm" type="submit"><?php echo store_icon('trash', 14); ?> Remove</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <aside class="card summary">
            <h2>Order summary</h2>
            <div class="summary-row"><span>Subtotal (<?php echo count($items); ?>)</span><span><?php echo store_price($total); ?></span></div>
            <div class="summary-row"><span>Delivery</span><span>We'll contact you</span></div>
            <div class="summary-total"><span>Total</span><span><?php echo store_price($total); ?></span></div>
            <a href="checkout.php" class="btn btn-primary btn-lg btn-block">Proceed to checkout <?php echo store_icon('arrow', 18); ?></a>
            <div class="secure-note"><?php echo store_icon('lock', 14); ?> Secure payment with Paystack</div>
        </aside>
    </div>
<?php endif; ?>

<?php store_footer(); ?>
