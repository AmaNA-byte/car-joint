<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/../includes/store.php';
store_header('Privacy policy', 'privacy');
?>

<div class="prose">
    <h1 class="page-title">Privacy policy</h1>
    <p>This Privacy Policy explains how <?php echo store_e(STORE_NAME); ?> collects, uses, and protects your personal information.</p>

    <h2>1. Information we collect</h2>
    <ul>
        <li>Account details (name, email, phone number, password hash).</li>
        <li>Order and delivery details when you buy a car.</li>
        <li>Basic device and usage information (e.g., pages visited, actions taken).</li>
    </ul>

    <h2>2. How we use your information</h2>
    <ul>
        <li>To create and manage your account.</li>
        <li>To process your orders and arrange handover of your car.</li>
        <li>To improve the platform and support you when you need help.</li>
    </ul>

    <h2>3. Who can see your information</h2>
    <ul>
        <li>Our staff can see your details to process orders and support you.</li>
        <li>Other customers cannot see your personal information.</li>
        <li>We do not sell your personal information to third parties.</li>
    </ul>

    <h2>4. Security</h2>
    <p>
        We use reasonable technical measures to keep your account and data safe. However, no system is 100% secure,
        so you should also keep your password safe and log out on shared devices.
    </p>

    <h2>5. Your choices</h2>
    <ul>
        <li>You can update your name and password from your account.</li>
        <li>You can request that we deactivate your account if you no longer wish to use it.</li>
    </ul>
</div>

<?php store_footer(); ?>
