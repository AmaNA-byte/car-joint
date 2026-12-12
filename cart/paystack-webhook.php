<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: headers (this URL is exempt from CSRF, see security.php)
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/paystack.php';

/**
 * Paystack calls this URL from its own servers when a payment succeeds, so an
 * order is marked paid even if the buyer closes the tab before coming back.
 *
 * Set it in the Paystack dashboard → Settings → API Keys & Webhooks:
 *   https://<your-domain>/cart/paystack-webhook.php
 *
 * Nothing in the request is trusted until:
 *   1. the X-Paystack-Signature header matches an HMAC-SHA512 of the body made
 *      with our secret key (only Paystack and we know it), and
 *   2. the reference is one we created and the amount equals the order total.
 */

function webhook_done(int $code, string $note = ''): void {
    if ($note !== '') error_log('Paystack webhook: ' . $note);
    http_response_code($code);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') webhook_done(405);
if (PAYSTACK_SECRET_KEY === '') webhook_done(500, 'secret key is not set');

$body = file_get_contents('php://input', false, null, 0, 100000);
$sent = (string)($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '');
if ($body === '' || $sent === '' || !hash_equals(hash_hmac('sha512', $body, PAYSTACK_SECRET_KEY), $sent)) {
    webhook_done(401, 'bad signature from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
}

$event = json_decode($body, true);
if (!is_array($event)) webhook_done(400, 'body is not JSON');

// Only successful charges matter; tell Paystack "received" for everything else.
if (($event['event'] ?? '') !== 'charge.success') webhook_done(200);

$data = $event['data'] ?? [];
$reference = (string)($data['reference'] ?? '');
if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $reference)) webhook_done(200, 'odd reference');

$db = (new Database())->getConnection();
$stmt = $db->prepare("
    SELECT t.transaction_id, t.order_id, t.user_id, t.payment_status, o.total_amount
    FROM transactions t JOIN orders o ON o.order_id = t.order_id
    WHERE t.paystack_reference = :ref LIMIT 1
");
$stmt->execute([':ref' => $reference]);
$tx = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$tx) webhook_done(200, "unknown reference $reference");
if ($tx['payment_status'] === 'successful') webhook_done(200);   // already confirmed by paystack-verify.php

$expected = (int)round(((float)$tx['total_amount']) * 100);
if (($data['status'] ?? '') !== 'success' || (int)($data['amount'] ?? 0) !== $expected) {
    webhook_done(200, "amount/status mismatch for $reference: expected $expected, got " . (int)($data['amount'] ?? 0));
}

try {
    $db->beginTransaction();
    $db->prepare("UPDATE transactions
                  SET payment_status = 'successful', currency = :cur, payment_method = :pm, metadata = :m
                  WHERE transaction_id = :id AND payment_status <> 'successful'")
       ->execute([
           ':cur' => substr((string)($data['currency'] ?? 'GHS'), 0, 10),
           ':pm'  => substr((string)($data['channel'] ?? ''), 0, 50),
           ':m'   => substr($body, 0, 60000),
           ':id'  => $tx['transaction_id'],
       ]);
    $db->prepare("UPDATE orders SET order_status = 'paid', updated_at = NOW()
                  WHERE order_id = :id AND buyer_id = :uid AND order_status = 'pending_payment'")
       ->execute([':id' => $tx['order_id'], ':uid' => $tx['user_id']]);
    $db->commit();
} catch (Exception $e) {
    $db->rollBack();
    webhook_done(500, "could not record $reference: " . $e->getMessage());   // Paystack will retry
}
webhook_done(200);
