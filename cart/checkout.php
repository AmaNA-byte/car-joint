<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once '../config/database.php';
require_once __DIR__ . '/../includes/store.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$db = (new Database())->getConnection();

function h($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

// Get cart id
$stmt = $db->prepare("SELECT cart_id FROM shopping_cart WHERE user_id = :uid LIMIT 1");
$stmt->execute([':uid' => $userId]);
$cartId = (int)$stmt->fetchColumn();

if (!$cartId) {
    header('Location: index.php');
    exit;
}

// Load cart items
$stmt = $db->prepare("SELECT cart_item_id, item_type, item_id, quantity FROM cart_items WHERE cart_id = :cid AND item_type = 'car'");
$stmt->execute([':cid' => $cartId]);
$cartItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$cartItems) {
    header('Location: index.php');
    exit;
}

$errors = [];
$shipping_address = trim($_POST['shipping_address'] ?? '');
$shipping_city    = trim($_POST['shipping_city'] ?? '');
$shipping_country = trim($_POST['shipping_country'] ?? 'Ghana');
$delivery_method  = ($_POST['delivery_method'] ?? 'pickup') === 'delivery' ? 'delivery' : 'pickup';
$delivery_date    = (string)($_POST['delivery_date'] ?? '');
$cashOk           = store_cash_enabled();
$payment_method   = ($cashOk && ($_POST['payment_method'] ?? '') === 'cash') ? 'cash' : 'paystack';
// Handover dates customers can pick: from 2 days to 3 weeks ahead, no Sundays
$handoverDates = [];
for ($d = 2; $d <= 21; $d++) {
    $t = strtotime("+$d day");
    if (date('N', $t) == 7) continue;
    $handoverDates[date('Y-m-d', $t)] = date('D j M', $t);
}

// Build priced items + stock checks + summary rows
$items = [];
$total = 0.0;

foreach ($cartItems as $ci) {
    $type = $ci['item_type'];
    $id   = (int)$ci['item_id'];
    $qty  = (int)$ci['quantity'];

    if ($qty <= 0) continue;

    if ($type === 'car') {
        $q = $db->prepare("SELECT car_id, seller_id, brand, model, trim_level, year, price, status, approval_status FROM cars WHERE car_id = :id");
        $q->execute([':id' => $id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);

        if (!$row) { $errors[] = "A car in your cart no longer exists."; continue; }
        if ($row['approval_status'] !== 'approved') { $errors[] = "A car in your cart is not approved."; continue; }
        if ($row['status'] !== 'available') { $errors[] = "A car in your cart is no longer available."; continue; }
        if (store_car_held_by_other((int)$row['car_id'], $userId)) { $errors[] = store_car_title($row) . " is reserved by another customer right now."; continue; }

        $price = (float)$row['price'];
        $subtotal = $price * 1;

        $items[] = [
            'type' => 'car',
            'item_id' => (int)$row['car_id'],
            'seller_id' => (int)$row['seller_id'],
            'qty' => 1,
            'price' => $price,
            'subtotal' => $subtotal,
            'title' => store_car_title($row),
            'meta' => ''
        ];
        $total += $subtotal;

    }
}

// Confirm checkout
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($delivery_method === 'delivery' && ($shipping_address === '' || $shipping_city === '')) {
        $errors[] = "Please enter the address where we should deliver the car.";
    }
    if (!isset($handoverDates[$delivery_date])) {
        $errors[] = "Please choose a " . ($delivery_method === 'delivery' ? 'delivery' : 'pickup') . " date.";
    }
    // Each unpaid cash order reserves a car, so a customer can only have a couple open at once
    if ($payment_method === 'cash') {
        $open = $db->prepare("SELECT COUNT(*) FROM orders WHERE buyer_id = :u AND payment_method = 'cash' AND order_status = 'pending'");
        $open->execute([':u' => $userId]);
        if ((int)$open->fetchColumn() >= CASH_OPEN_ORDER_LIMIT) {
            $errors[] = 'You already have ' . CASH_OPEN_ORDER_LIMIT . ' cash orders waiting for handover. Please complete those first, or pay online.';
        }
    }

    if (empty($errors) && $total > 0) {
        try {
            $db->beginTransaction();

            // ✅ Create order as pending_payment
            $stmt = $db->prepare("
                INSERT INTO orders (buyer_id, total_amount, order_status, payment_method, shipping_address, shipping_city, shipping_country, delivery_method, delivery_date, created_at, updated_at)
                VALUES (:buyer_id, :total, :status, :pm, :addr, :city, :country, :dm, :dd, NOW(), NOW())
            ");
            $stmt->execute([
                ':buyer_id' => $userId,
                ':total' => $total,
                ':status' => $payment_method === 'cash' ? 'pending' : 'pending_payment',   // cash: reserved, paid at handover
                ':pm' => $payment_method,
                ':addr' => $shipping_address,
                ':city' => $shipping_city,
                ':country' => $shipping_country,
                ':dm' => $delivery_method,
                ':dd' => $delivery_date,
            ]);

            $orderId = (int)$db->lastInsertId();

            // Insert order items
            $stmtItem = $db->prepare("
                INSERT INTO order_items (order_id, seller_id, item_type, item_id, quantity, price, subtotal)
                VALUES (:order_id, :seller_id, :item_type, :item_id, :qty, :price, :subtotal)
            ");

            foreach ($items as $it) {
                $stmtItem->execute([
                    ':order_id' => $orderId,
                    ':seller_id' => $it['seller_id'],
                    ':item_type' => $it['type'],
                    ':item_id' => $it['item_id'],
                    ':qty' => $it['qty'],
                    ':price' => $it['price'],
                    ':subtotal' => $it['subtotal']
                ]);

                // Cars: lock as sold immediately
                if ($it['type'] === 'car') {
                    $upd = $db->prepare("
                        UPDATE cars
                        SET status = 'sold'
                        WHERE car_id = :id AND status = 'available'
                    ");
                    $upd->execute([':id' => $it['item_id']]);

                    if ($upd->rowCount() === 0) {
                        throw new Exception("Car purchase failed (no longer available).");
                    }
                }
            }

            // The buyer's own holds on these cars are now used up
            $db->prepare("UPDATE reservations SET status = 'purchased' WHERE user_id = :u AND status = 'active' AND car_id IN (" . implode(',', array_map(fn($it) => (int)$it['item_id'], $items)) . ")")
               ->execute([':u' => $userId]);

            // Clear cart
            $db->prepare("DELETE FROM cart_items WHERE cart_id = :cid")->execute([':cid' => $cartId]);

            $db->commit();

            // Online: on to Paystack. Cash: the order is placed, straight to the confirmation page.
            header('Location: ' . ($payment_method === 'cash' ? 'order-success.php?order_id=' . $orderId : 'paystack-initial.php?order_id=' . $orderId));
            exit;

        } catch (Exception $e) {
            $db->rollBack();
            error_log("checkout: " . $e->getMessage());
            $errors[] = strpos($e->getMessage(), "no longer available") !== false
                ? "Sorry, a car in your cart has just been sold. Please review your cart."
                : "Checkout failed. Please try again.";
        }
    }
}
?>
<?php
$checkoutThumbs = store_car_thumbs($db, array_column($items, 'item_id'));
store_header('Checkout', 'cart');
?>

<nav class="breadcrumbs" aria-label="Breadcrumb">
    <a href="index.php">Cart</a><span aria-hidden="true">/</span><span>Checkout</span>
</nav>

<h1 class="page-title">Checkout</h1>
<p class="page-subtitle">Choose how you get the car and how you'd like to pay.</p>

<?php if (!empty($errors)): ?>
    <div class="alert alert-error"><?php foreach ($errors as $e) echo h($e) . "<br>"; ?></div>
<?php endif; ?>

<form method="post" class="cart-grid">
    <section class="card">
        <h2>How do you want to get your car?</h2>
        <div class="choice-cards" role="radiogroup" aria-label="Pickup or delivery">
            <label class="choice-card">
                <input type="radio" name="delivery_method" value="pickup" <?php echo $delivery_method === 'pickup' ? 'checked' : ''; ?> data-delivery-choice>
                <span><?php echo store_icon('store', 22); ?><strong>Pick it up</strong><small>Collect it from our showroom, free</small></span>
            </label>
            <label class="choice-card">
                <input type="radio" name="delivery_method" value="delivery" <?php echo $delivery_method === 'delivery' ? 'checked' : ''; ?> data-delivery-choice>
                <span><?php echo store_icon('road', 22); ?><strong>Deliver it to me</strong><small>We bring it to your home or office</small></span>
            </label>
        </div>

        <div data-address<?php echo $delivery_method === 'delivery' ? '' : ' hidden'; ?>>
            <div class="form-group">
                <label for="addr">Delivery address *</label>
                <input id="addr" name="shipping_address" value="<?php echo h($shipping_address); ?>" placeholder="House number, street, area">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="city">City *</label>
                    <input id="city" name="shipping_city" value="<?php echo h($shipping_city); ?>" placeholder="e.g. Accra">
                </div>
                <div class="form-group">
                    <label for="country">Country</label>
                    <input id="country" name="shipping_country" value="<?php echo h($shipping_country ?: 'Ghana'); ?>">
                </div>
            </div>
        </div>

        <div class="form-group">
            <label for="ddate"><span data-date-label><?php echo $delivery_method === 'delivery' ? 'Delivery' : 'Pickup'; ?></span> date *</label>
            <select id="ddate" name="delivery_date" required>
                <option value="">Choose a date</option>
                <?php foreach ($handoverDates as $val => $label): ?>
                    <option value="<?php echo $val; ?>"<?php echo $delivery_date === $val ? ' selected' : ''; ?>><?php echo h($label); ?></option>
                <?php endforeach; ?>
            </select>
            <small class="muted">Our team will call you to confirm the time.</small>
        </div>

        <div class="guarantee-note">
            <?php echo store_icon('shield', 20); ?>
            <div><strong><?php echo (int)store_setting('return_days'); ?>-day money-back guarantee</strong><br><small>Not the right car? Return it within <?php echo (int)store_setting('return_days'); ?> days for a full refund. <a href="../pages/returns.php" target="_blank">See the terms</a>.</small></div>
        </div>

        <h2 style="margin-top:1.5rem;">How do you want to pay?</h2>
        <div class="choice-cards" role="radiogroup" aria-label="Payment method">
            <label class="choice-card">
                <input type="radio" name="payment_method" value="paystack" <?php echo $payment_method === 'paystack' ? 'checked' : ''; ?> data-pay-choice>
                <span><?php echo store_icon('lock', 22); ?><strong>Pay online now</strong><small>Card or mobile money, securely with Paystack</small></span>
            </label>
            <?php if ($cashOk): ?>
            <label class="choice-card">
                <input type="radio" name="payment_method" value="cash" <?php echo $payment_method === 'cash' ? 'checked' : ''; ?> data-pay-choice>
                <span><?php echo store_icon('wallet', 22); ?><strong>Pay cash at handover</strong><small><span data-cash-where><?php echo $delivery_method === 'delivery' ? 'Pay the driver when the car is delivered' : 'Pay at our showroom when you collect it'; ?></span></small></span>
            </label>
            <?php endif; ?>
        </div>
        <p class="muted small" style="margin:0.4rem 0 0;" data-pay-note><?php echo $payment_method === 'cash'
            ? 'We reserve the car for you. Bring the full amount in cash on the ' . ($delivery_method === 'delivery' ? 'delivery' : 'pickup') . ' day; we\'ll give you a receipt.'
            : 'You\'ll go to Paystack to pay after confirming.'; ?></p>
    </section>
<script>
document.querySelectorAll('[data-delivery-choice]').forEach(function (r) {
    r.addEventListener('change', function () {
        var del = document.querySelector('[data-delivery-choice][value="delivery"]').checked;
        document.querySelector('[data-address]').hidden = !del;
        document.querySelector('[data-date-label]').textContent = del ? 'Delivery' : 'Pickup';
        payText();
    });
});
// Payment choice: update the button and the note
function payText() {
    var cash = document.querySelector('[data-pay-choice][value="cash"]');
    cash = cash && cash.checked;
    var del = document.querySelector('[data-delivery-choice][value="delivery"]').checked;
    var where = document.querySelector('[data-cash-where]');
    if (where) where.textContent = del ? 'Pay the driver when the car is delivered' : 'Pay at our showroom when you collect it';
    document.querySelector('[data-pay-note]').textContent = cash
        ? 'We reserve the car for you. Bring the full amount in cash on the ' + (del ? 'delivery' : 'pickup') + ' day; we\'ll give you a receipt.'
        : 'You\'ll go to Paystack to pay after confirming.';
    document.querySelector('[data-pay-btn]').innerHTML = cash ? document.querySelector('[data-pay-btn]').dataset.cash : document.querySelector('[data-pay-btn]').dataset.online;
    document.querySelector('[data-secure-note]').hidden = cash;
}
document.querySelectorAll('[data-pay-choice]').forEach(function (r) { r.addEventListener('change', payText); });
</script>

    <aside class="card summary">
        <h2>Your order</h2>
        <?php foreach ($items as $it): ?>
            <?php $img = $checkoutThumbs[(int)$it['item_id']] ?? null; ?>
            <div class="summary-item">
                <span class="cart-thumb">
                    <?php if ($img): ?><img src="<?php echo h(store_img_src($img)); ?>" alt=""><?php else: ?><?php echo store_icon('car', 22); ?><?php endif; ?>
                </span>
                <div>
                    <strong><?php echo h($it['title']); ?></strong>
                    <span class="muted"><?php echo h($it['meta']); ?></span>
                </div>
                <span class="small" style="font-weight:700;"><?php echo store_price($it['subtotal']); ?></span>
            </div>
        <?php endforeach; ?>
        <div class="summary-total"><span>Total</span><span><?php echo store_price($total); ?></span></div>
        <?php $btnOnline = store_icon('lock', 18) . ' Confirm &amp; pay'; $btnCash = store_icon('check', 18) . ' Place order, pay cash at handover'; ?>
        <button class="btn btn-primary btn-lg btn-block" type="submit" data-pay-btn data-online="<?php echo h($btnOnline); ?>" data-cash="<?php echo h($btnCash); ?>"<?php echo empty($items) ? ' disabled' : ''; ?>><?php echo $payment_method === 'cash' ? $btnCash : $btnOnline; ?></button>
        <div class="secure-note" data-secure-note<?php echo $payment_method === 'cash' ? ' hidden' : ''; ?>><?php echo store_icon('shield', 14); ?> Payments are processed by Paystack</div>
        <p style="text-align:center;margin:0.8rem 0 0;"><a class="small" href="index.php">← Back to cart</a></p>
    </aside>
</form>

<?php store_footer(); ?>
