<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/../includes/store.php';
store_header('FAQ', 'faq');
?>

<h1 class="page-title">Frequently asked questions</h1>
<p class="page-subtitle">Can't find what you're looking for? <a href="contact.php">Contact us</a>.</p>

<div class="faq">
    <details open>
        <summary>How do I create an account?</summary>
        <p>Click “Create account” at the bottom of the menu, fill in your details, and verify your email with the 6-digit code we send you.</p>
    </details>
    <details>
        <summary>Can I sell my car on this website?</summary>
        <p>No. All cars on this website are sold directly by <?php echo store_e(STORE_NAME); ?>. If you'd like to talk to us about your car, please <a href="contact.php">contact us</a>.</p>
    </details>
    <details>
        <summary>Are the cars inspected?</summary>
        <p>Yes. Every car is checked by our team before it goes on sale. You're welcome to see the car in person before handover.</p>
    </details>
    <details>
        <summary>How does the cart and checkout work?</summary>
        <p>When you find a car, click “Add to cart”. Open your cart from the menu, then go to checkout, where you choose pickup or delivery and how to pay: online with Paystack (card or mobile money), or in cash when you get the car.</p>
    </details>
    <details>
        <summary>What if I have a problem with my order?</summary>
        <p>Get in touch using the <a href="contact.php">contact page</a> and include your order number. Our team will help you as quickly as possible.</p>
    </details>
</div>

<?php store_footer(); ?>
