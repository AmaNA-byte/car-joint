<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/../includes/store.php';
store_header('How it works', 'how');
?>

<h1 class="page-title">How <?php echo store_e(STORE_NAME); ?> works</h1>
<p class="page-subtitle">Buying your next car from <?php echo store_e(STORE_NAME); ?> in a few simple steps.</p>

<div class="steps" style="grid-template-columns:repeat(auto-fit,minmax(260px,1fr));">
    <div class="step-card">
        <div class="step-num">1</div>
        <h3>Create an account</h3>
        <p>Register using your email and verify your account with a secure 6-digit code. <a href="../register.php">Create an account</a></p>
    </div>
    <div class="step-card">
        <div class="step-num">2</div>
        <h3>Browse cars</h3>
        <p>Explore our cars, all inspected by our team. Filter by type, price and more. <a href="../cars.php">Browse cars</a></p>
    </div>
    <div class="step-card">
        <div class="step-num">3</div>
        <h3>Add to your cart</h3>
        <p>Add the cars you want to your cart, then go to checkout.</p>
    </div>
    <div class="step-card">
        <div class="step-num">4</div>
        <h3>Check out securely</h3>
        <p>Choose pickup or delivery, then pay online with Paystack (card or mobile money) or in cash when you get the car.</p>
    </div>
    <div class="step-card">
        <div class="step-num">5</div>
        <h3>Track your orders</h3>
        <p>View your order history and order details from your account. <a href="../dashboard/orders.php">My orders</a></p>
    </div>
    <div class="step-card">
        <div class="step-num">6</div>
        <h3>Collect your car</h3>
        <p>Our team will contact you to arrange inspection and handover of your new car. <a href="contact.php">Contact us</a></p>
    </div>
</div>

<?php store_footer(); ?>
