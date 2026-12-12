<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/../includes/store.php';
store_header('Terms & conditions', 'terms');
?>

<div class="prose">
    <h1 class="page-title">Terms &amp; conditions</h1>
    <p>These Terms govern your use of the <?php echo store_e(STORE_NAME); ?> website. By using this site, you agree to comply with them.</p>

    <h2>1. Use of the platform</h2>
    <ul>
        <li>You must provide accurate information when creating an account.</li>
        <li>You are responsible for all activity under your account.</li>
        <li>You agree not to misuse the site, attempt fraud, or harm other users.</li>
    </ul>

    <h2>2. Cars &amp; prices</h2>
    <ul>
        <li>All cars on this website are sold by <?php echo store_e(STORE_NAME); ?>.</li>
        <li>We do our best to keep car details, photos and prices accurate, and may update or withdraw a car at any time.</li>
        <li>A car is only reserved for you once your order is confirmed.</li>
    </ul>

    <h2>3. Payments &amp; transactions</h2>
    <ul>
        <li>Online payments are processed securely by Paystack, which has its own terms. If you choose to pay cash, the full amount is due at handover and you receive a receipt; the car is reserved for you until then.</li>
        <li>Handover of your car is arranged with our team after payment.</li>
        <li>If there is a problem with your order, please contact us so we can resolve it.</li>
    </ul>

    <h2>4. Limitation of liability</h2>
    <p>
        This website is provided “as is”. While we take care to describe every car accurately, we recommend
        seeing the car in person before handover.
    </p>

    <h2>5. Changes to these Terms</h2>
    <p>
        We may update these Terms from time to time. When we do, we will update the date on this page.
        Your continued use of this website means you accept the updated Terms.
    </p>
</div>

<?php store_footer(); ?>
