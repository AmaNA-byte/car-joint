<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once '../config/database.php';
require_once '../config/paystack.php';


if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$orderId = (int)($_GET['order_id'] ?? 0);
if ($orderId <= 0) die('Invalid order');

$db = (new Database())->getConnection();

// Load order (must belong to buyer + must be pending_payment)
$stmt = $db->prepare("
    SELECT order_id, buyer_id, total_amount, order_status
    FROM orders
    WHERE order_id = :id AND buyer_id = :uid
    LIMIT 1
");
$stmt->execute([
    ':id'  => $orderId,
    ':uid' => (int)$_SESSION['user_id']
]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) die('Order not found');
if ($order['order_status'] !== 'pending_payment') die('Order is not pending payment');

$email = $_SESSION['email'] ?? '';
if ($email === '') die('Email missing in session');

// Paystack amount must be in pesewas
$amountPesewas = (int)round(((float)$order['total_amount']) * 100);

// Callback URL: this same folder, on whatever address the site is running at
// (works for localhost/car_hub 2 and for the live domain alike).
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$cartPath = str_replace('%2F', '/', rawurlencode(rtrim(dirname($_SERVER['SCRIPT_NAME']), '/')));
$callbackUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . $cartPath . '/paystack-verify.php';

// Unique, unguessable reference
$reference = "CARHUB_" . $orderId . "_" . bin2hex(random_bytes(8));

// Record the payment attempt. paystack-verify.php only accepts references
// that were created here, for this buyer and this order.
$stmtTx = $db->prepare("
    INSERT INTO transactions (order_id, user_id, paystack_reference, amount, currency, payment_status)
    VALUES (:order_id, :uid, :ref, :amt, 'GHS', 'pending')
");
$stmtTx->execute([
    ':order_id' => $orderId,
    ':uid'      => (int)$_SESSION['user_id'],
    ':ref'      => $reference,
    ':amt'      => (float)$order['total_amount']
]);

$payload = [
    'email'        => $email,
    'amount'       => $amountPesewas,
    'reference'    => $reference,
    'callback_url' => $callbackUrl,
    'metadata'     => [
        'order_id' => $orderId
    ]
];

$ch = curl_init(PAYSTACK_BASE_URL . '/transaction/initialize');

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . PAYSTACK_SECRET_KEY,
        'Content-Type: application/json'
    ],
    CURLOPT_POSTFIELDS => json_encode($payload),

    CURLOPT_SSL_VERIFYPEER => PAYSTACK_VERIFY_SSL,
    CURLOPT_SSL_VERIFYHOST => PAYSTACK_VERIFY_SSL ? 2 : 0,
]);


$response = curl_exec($ch);

if ($response === false) {
    $err = curl_error($ch);
    curl_close($ch);
    die("cURL error: " . htmlspecialchars($err));
}
curl_close($ch);

$result = json_decode($response, true);

if (!$result || empty($result['status'])) {
    die("Paystack init failed: " . htmlspecialchars($response));
}

if (empty($result['data']['authorization_url'])) {
    die("Paystack init missing authorization_url: " . htmlspecialchars($response));
}

// Redirect buyer to Paystack checkout page
header("Location: " . $result['data']['authorization_url']);
exit;