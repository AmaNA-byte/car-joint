<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once '../config/database.php';
require_once '../config/paystack.php';

/**
 * Paystack sends the buyer back here after paying. The browser redirect is
 * NOT trusted: we ask Paystack directly, then only mark the order paid if
 *   - the reference was created by paystack-initial.php for this buyer,
 *   - Paystack says the payment succeeded,
 *   - the amount paid equals the order total.
 */

function payment_fail(string $message): void {
    http_response_code(400);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Payment problem</title>'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"></head>'
        . '<body style="font-family:system-ui,sans-serif;max-width:34rem;margin:15vh auto;padding:0 1.25rem;line-height:1.5">'
        . '<h1 style="font-size:1.4rem">We couldn\'t confirm your payment</h1><p>' . htmlspecialchars($message) . '</p>'
        . '<p>If money left your account, contact us with your order number and we\'ll sort it out.</p>'
        . '<p><a href="../dashboard/orders.php">Go to my orders</a></p></body></html>';
    exit;
}

if (empty($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}
$userId = (int)$_SESSION['user_id'];

$reference = (string)($_GET['reference'] ?? '');
if ($reference === '' || !preg_match('/^[A-Za-z0-9_-]{1,100}$/', $reference)) {
    payment_fail('No valid payment reference was provided.');
}

$db = (new Database())->getConnection();

// 1. The reference must be one we created, for this buyer
$stmt = $db->prepare("
    SELECT t.transaction_id, t.order_id, t.payment_status, o.total_amount, o.order_status
    FROM transactions t
    JOIN orders o ON o.order_id = t.order_id
    WHERE t.paystack_reference = :ref AND t.user_id = :uid AND o.buyer_id = :uid2
    LIMIT 1
");
$stmt->execute([':ref' => $reference, ':uid' => $userId, ':uid2' => $userId]);
$tx = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$tx) {
    payment_fail('This payment reference does not match any of your orders.');
}
$orderId = (int)$tx['order_id'];

// Already confirmed (e.g. the page was refreshed): nothing more to do
if ($tx['payment_status'] === 'successful') {
    header('Location: order-success.php?order_id=' . $orderId);
    exit;
}

// 2. Ask Paystack what really happened
$ch = curl_init(PAYSTACK_BASE_URL . '/transaction/verify/' . rawurlencode($reference));
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . PAYSTACK_SECRET_KEY],
    CURLOPT_SSL_VERIFYPEER => PAYSTACK_VERIFY_SSL,
    CURLOPT_SSL_VERIFYHOST => PAYSTACK_VERIFY_SSL ? 2 : 0,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
curl_close($ch);

if ($response === false || $httpCode !== 200) {
    error_log("Paystack verify failed for $reference: HTTP $httpCode $curlError " . substr((string)$response, 0, 500));
    payment_fail('We could not reach the payment provider. Please refresh this page in a minute.');
}

$result = json_decode($response, true);
$data = $result['data'] ?? null;

if (empty($result['status']) || !is_array($data) || ($data['status'] ?? '') !== 'success') {
    $db->prepare("UPDATE transactions SET payment_status = 'failed', metadata = :m WHERE transaction_id = :id")
       ->execute([':m' => substr((string)$response, 0, 60000), ':id' => $tx['transaction_id']]);
    payment_fail('The payment was not completed.');
}

// 3. Paystack must be talking about this exact reference and the full amount
$expectedPesewas = (int)round(((float)$tx['total_amount']) * 100);
if (($data['reference'] ?? '') !== $reference || (int)($data['amount'] ?? 0) !== $expectedPesewas) {
    error_log("Paystack amount/reference mismatch for $reference: expected $expectedPesewas, got " . ($data['amount'] ?? 'none'));
    payment_fail('The amount paid does not match your order total.');
}

// 4. Mark the transaction successful and the order paid (only if it was still waiting)
try {
    $db->beginTransaction();
    $db->prepare("UPDATE transactions
                  SET payment_status = 'successful', currency = :cur, payment_method = :pm, metadata = :m
                  WHERE transaction_id = :id")
       ->execute([
           ':cur' => substr((string)($data['currency'] ?? 'GHS'), 0, 10),
           ':pm'  => substr((string)($data['channel'] ?? ''), 0, 50),
           ':m'   => substr((string)$response, 0, 60000),
           ':id'  => $tx['transaction_id'],
       ]);
    $db->prepare("UPDATE orders SET order_status = 'paid', updated_at = NOW()
                  WHERE order_id = :id AND buyer_id = :uid AND order_status = 'pending_payment'")
       ->execute([':id' => $orderId, ':uid' => $userId]);
    $db->commit();
} catch (Exception $e) {
    $db->rollBack();
    error_log("Could not record payment $reference: " . $e->getMessage());
    payment_fail('Your payment went through but we could not update your order.');
}

header('Location: order-success.php?order_id=' . $orderId);
exit;
