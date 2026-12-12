<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/../includes/store.php';
$days = (int)store_setting('return_days');
store_header($days . '-day money-back guarantee', 'returns');
?>

<div class="prose">
    <span class="finder-badge"><?php echo store_icon('refresh', 16); ?> Buy with confidence</span>
    <h1 class="page-title"><?php echo $days; ?>-day money-back guarantee</h1>
    <p class="page-subtitle">Live with your car for <?php echo $days; ?> days. Drive it to work, take the family out, park it at home. If it isn't right for you, bring it back for a full refund.</p>

    <h2>How it works</h2>
    <ol>
        <li><strong>Get your car.</strong> Your <?php echo $days; ?> days start on the day you collect it or we deliver it.</li>
        <li><strong>Changed your mind?</strong> Contact us within <?php echo $days; ?> days through the <a href="contact.php">contact page</a>, or from your order in your account.</li>
        <li><strong>Return it.</strong> Bring the car back to our showroom, or we'll arrange to collect it.</li>
        <li><strong>Get your money back.</strong> Once we've checked the car, we refund what you paid for it to the payment method you used, normally within 10 working days.</li>
    </ol>

    <h2>Conditions</h2>
    <ul>
        <li>The return is requested within <?php echo $days; ?> days of handover.</li>
        <li>The car has been driven no more than 400 km since handover.</li>
        <li>It comes back in the same condition: no new damage, accidents or modifications, and it has not been used for commercial hire.</li>
        <li>All keys, documents and accessories that came with the car are returned.</li>
        <li>One return per customer every 12 months.</li>
    </ul>

    <h2>Good to know</h2>
    <ul>
        <li>If there is new damage, we may deduct the cost of the repair from your refund. We'll show you the assessment first.</li>
        <li>You can also exchange the car for another car from our showroom instead of a refund.</li>
        <li>This guarantee is in addition to your rights under Ghanaian consumer law.</li>
    </ul>

    <p><a class="btn btn-primary" href="../cars.php">Browse cars</a> <a class="btn btn-secondary" href="contact.php">Ask a question</a></p>
</div>

<?php store_footer(); ?>
