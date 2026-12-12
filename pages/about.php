<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/../includes/store.php';
store_header('About us', 'about');
?>

<div class="prose">
    <span class="eyebrow">About <?php echo store_e(STORE_NAME); ?></span>
    <h1 class="page-title" style="margin-top:0.4rem;">Buying a car, made simple</h1>
    <p>
        <?php echo store_e(STORE_NAME); ?> sells quality new and used cars directly to customers.
        Every car is inspected by our team, priced fairly, and can be bought online in a few clicks.
    </p>

    <h2>Our mission</h2>
    <p>
        To make buying a car in Ghana reliable and stress-free — where transparency,
        fair pricing, and convenience come first.
    </p>
</div>

<h2 class="section-title" style="margin-top:2rem;">Why <?php echo store_e(STORE_NAME); ?>?</h2>
<div class="feature-list">
    <div class="trust"><span class="trust-icon"><?php echo store_icon('shield'); ?></span><span><strong>Inspected cars</strong><small>Every car is checked before it goes on sale</small></span></div>
    <div class="trust"><span class="trust-icon"><?php echo store_icon('lock'); ?></span><span><strong>Secure transactions</strong><small>Online checkout powered by Paystack</small></span></div>
    <div class="trust"><span class="trust-icon"><?php echo store_icon('cart'); ?></span><span><strong>Easy checkout</strong><small>Simple cart and order tracking</small></span></div>
    <div class="trust"><span class="trust-icon"><?php echo store_icon('user'); ?></span><span><strong>Sold direct</strong><small>No middlemen — you buy straight from us</small></span></div>
</div>

<?php
require_once __DIR__ . '/../includes/showroom.php';
$credits = showroom_all_credits(store_db());
if ($credits): ?>
<section class="prose credits" id="3d-credits">
    <h2>3D model credits</h2>
    <p>The 3D cars in our showroom were made by these artists and shared on Sketchfab under Creative Commons licences. We resized some files and made the paint colour changeable.</p>
    <ul class="credit-list">
        <?php foreach ($credits as $c): ?>
            <li><strong><?php echo store_e($c['brand'] . ' ' . $c['model']); ?></strong> – <?php echo showroom_credit_html($c); ?></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php store_footer(); ?>
