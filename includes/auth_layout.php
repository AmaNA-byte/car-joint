<?php
// Split-screen layout for login / register / password pages:
// car video on the left, form on the right.
require_once __DIR__ . '/store.php';

function auth_header(string $title, string $heading, string $subheading): void {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo store_e($title); ?> · <?php echo store_e(STORE_NAME); ?></title>
    <link rel="preload" href="<?php echo store_e(store_url('assets/fonts/poppins-latin-400-normal.woff2')); ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?php echo store_e(store_url('assets/fonts/poppins-latin-600-normal.woff2')); ?>" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/poppins.css')); ?>?v=1">
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/auth.css')); ?>?v=6">
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/auth-glass.css')); ?>?v=3">
</head>
<body>
<div class="auth">
    <aside class="auth-visual">
        <video autoplay muted loop playsinline preload="metadata" poster="<?php echo store_e(store_url('assets/images/login-bg.webp')); ?>">
            <source src="<?php echo store_e(store_url('assets/videos/hero.mp4')); ?>" type="video/mp4">
        </video>
        <div class="auth-visual-inner">
            <a class="auth-brand" href="<?php echo store_e(store_url('index.php')); ?>">
                <span class="auth-brand-mark"><?php echo store_logo_mark(); ?></span>
                <span><?php echo store_e(STORE_NAME); ?><small><?php echo store_e(STORE_TAGLINE); ?></small></span>
            </a>
            <div class="auth-pitch">
                <h2>Your next car is <span>one click away.</span></h2>
                <ul>
                    <li><?php echo store_icon('shield', 18); ?> Every car inspected by our team</li>
                    <li><?php echo store_icon('lock', 18); ?> Pay online with Paystack or in cash</li>
                    <li><?php echo store_icon('box', 18); ?> Track your orders from your account</li>
                </ul>
            </div>
        </div>
    </aside>

    <main class="auth-main">
        <div class="auth-top">
            <a class="auth-back" href="<?php echo store_e(store_url('index.php')); ?>"><?php echo store_icon('back', 16); ?> Back to shop</a>
        </div>
        <div class="auth-card">
            <a class="auth-brand auth-brand-mobile" href="<?php echo store_e(store_url('index.php')); ?>">
                <span class="auth-brand-mark"><?php echo store_logo_mark(); ?></span>
                <span><?php echo store_e(STORE_NAME); ?></span>
            </a>
            <h1><?php echo store_e($heading); ?></h1>
            <p class="auth-sub"><?php echo $subheading; ?></p>
    <?php
}

function auth_footer(): void {
    ?>
        </div>
        <div class="auth-legal">
            <a href="<?php echo store_e(store_url('pages/terms.php')); ?>">Terms</a> ·
            <a href="<?php echo store_e(store_url('pages/privacy.php')); ?>">Privacy</a> ·
            <a href="<?php echo store_e(store_url('pages/contact.php')); ?>">Help</a>
        </div>
    </main>
</div>
<script src="<?php echo store_e(store_url('assets/js/auth.js')); ?>?v=4"></script>
</body>
</html>
    <?php
}

// Prints a list of error messages (already-safe strings are escaped here).
function auth_errors(array $errors, string $extraHtml = ''): void {
    if (empty($errors)) return;
    echo '<div class="alert alert-error">' . store_icon('info', 18) . '<div>';
    foreach ($errors as $e) echo '<div>' . store_e(strip_tags((string)$e)) . '</div>';
    echo $extraHtml . '</div></div>';
}

function auth_success(string $message, string $extraHtml = ''): void {
    if ($message === '') return;
    echo '<div class="alert alert-success">' . store_icon('check', 18) . '<div>' . store_e(strip_tags($message)) . $extraHtml . '</div></div>';
}

// Input with a leading icon. $attrs is raw attribute HTML.
function auth_field(string $label, string $icon, string $attrs, string $after = ''): void {
    $isPassword = strpos($attrs, 'type="password"') !== false;
    ?>
    <div class="field">
        <label><?php echo store_e($label); ?></label>
        <div class="input-wrap">
            <?php echo store_icon($icon, 18); ?>
            <input <?php echo $attrs; ?>>
            <?php if ($isPassword): ?>
                <button type="button" class="toggle-pass" aria-label="Show password" data-toggle-pass>Show</button>
            <?php endif; ?>
        </div>
        <?php echo $after; ?>
    </div>
    <?php
}
