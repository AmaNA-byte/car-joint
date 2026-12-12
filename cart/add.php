<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// car_hub/cart/add.php
require_once '../config/database.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
// Only by POST (the button is a form with the CSRF token). A plain visit just goes back to the car.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $id = (int)($_GET['id'] ?? 0);
    header('Location: ' . ($id > 0 ? '../car-details.php?id=' . $id : 'index.php'));
    exit;
}
$type = $_POST['type'] ?? '';
$id   = (int)($_POST['id'] ?? 0);

if ($type !== 'car' || $id <= 0) {
    header('Location: index.php');
    exit;
}

$db = (new Database())->getConnection();

// Only cars that are on sale can go in the cart
$stmt = $db->prepare("SELECT COUNT(*) FROM cars WHERE car_id = :id AND status = 'available' AND approval_status = 'approved'");
$stmt->execute([':id' => $id]);
if (!(int)$stmt->fetchColumn()) {
    header('Location: ../car-details.php?id=' . $id);
    exit;
}
// Held for someone else (free 48-hour reservation)?
require_once __DIR__ . '/../includes/store.php';
if (store_car_held_by_other($id, (int)$_SESSION['user_id'])) {
    $_SESSION['reserve_flash'] = ['error', 'This car is reserved by another customer right now. Save it and check back later.'];
    header('Location: ../car-details.php?id=' . $id);
    exit;
}

// Find or create cart
$stmt = $db->prepare("SELECT cart_id FROM shopping_cart WHERE user_id = :uid LIMIT 1");
$stmt->execute([':uid' => $userId]);
$cartId = (int)$stmt->fetchColumn();

if (!$cartId) {
    $stmt = $db->prepare("INSERT INTO shopping_cart (user_id, created_at, updated_at) VALUES (:uid, NOW(), NOW())");
    $stmt->execute([':uid' => $userId]);
    $cartId = (int)$db->lastInsertId();
}

// Check existing cart row
$stmt = $db->prepare("
    SELECT cart_item_id, quantity
    FROM cart_items
    WHERE cart_id = :cid AND item_type = :type AND item_id = :iid
    LIMIT 1
");
$stmt->execute([':cid' => $cartId, ':type' => $type, ':iid' => $id]);
$existing = $stmt->fetch(PDO::FETCH_ASSOC);

// Cars are always quantity 1
if (!$existing) {
    $stmt = $db->prepare("
        INSERT INTO cart_items (cart_id, item_type, item_id, quantity, added_at)
        VALUES (:cid, 'car', :iid, 1, NOW())
    ");
    $stmt->execute([':cid' => $cartId, ':iid' => $id]);
}

// Always go to the cart (never to an address taken from the request)
header('Location: index.php?added=1');
exit;