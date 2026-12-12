<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Free 48-hour hold on a car (POST from the car's page). Also cancels a hold.
require_once __DIR__ . '/includes/store.php';

$carId = (int)($_POST['car_id'] ?? 0);
$back  = 'car-details.php?id=' . $carId;
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$carId) { header('Location: cars.php'); exit; }
if (!store_is_logged_in()) { header('Location: login.php'); exit; }

$db = store_db();
$userId = (int)$_SESSION['user_id'];
$hours  = max(1, min(168, (int)store_setting('reserve_hours')));
$flash  = function (string $type, string $msg) { $_SESSION['reserve_flash'] = [$type, $msg]; };

if (($_POST['action'] ?? '') === 'cancel') {
    $db->prepare("UPDATE reservations SET status = 'cancelled' WHERE car_id = :c AND user_id = :u AND status = 'active'")
       ->execute([':c' => $carId, ':u' => $userId]);
    $flash('info', 'Your hold has been cancelled. The car is available to others again.');
    header('Location: ' . $back);
    exit;
}

try {
    $db->beginTransaction();
    // Lock this car's reservations so two people can't reserve it at the same moment
    $stmt = $db->prepare("SELECT car_id FROM cars WHERE car_id = :c AND status = 'available' AND approval_status = 'approved' FOR UPDATE");
    $stmt->execute([':c' => $carId]);
    if (!$stmt->fetchColumn()) throw new RuntimeException('This car is no longer available.');

    $stmt = $db->prepare("SELECT user_id, expires_at FROM reservations WHERE car_id = :c AND status = 'active' AND expires_at > NOW() LIMIT 1");
    $stmt->execute([':c' => $carId]);
    $held = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($held && (int)$held['user_id'] === $userId) throw new RuntimeException('You are already holding this car.');
    if ($held) throw new RuntimeException('Someone else is holding this car right now. You can save it and check back later.');

    $stmt = $db->prepare("SELECT COUNT(*) FROM reservations WHERE user_id = :u AND status = 'active' AND expires_at > NOW()");
    $stmt->execute([':u' => $userId]);
    if ((int)$stmt->fetchColumn() >= 2) throw new RuntimeException('You can hold up to 2 cars at a time. Cancel a hold first.');

    $db->prepare("INSERT INTO reservations (car_id, user_id, expires_at) VALUES (:c, :u, NOW() + INTERVAL :h HOUR)")
       ->execute([':c' => $carId, ':u' => $userId, ':h' => $hours]);
    $db->commit();
    $flash('ok', "Reserved! This car is held for you for $hours hours. Nobody else can buy it in that time. Buy it, book a test drive, or cancel the hold below.");
} catch (RuntimeException $e) {
    if ($db->inTransaction()) $db->rollBack();
    $flash('error', $e->getMessage());
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('reserve: ' . $e->getMessage());
    $flash('error', 'We could not reserve the car right now. Please try again.');
}
header('Location: ' . $back);
