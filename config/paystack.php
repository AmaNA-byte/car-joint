<?php
// Paystack settings. The keys live in the private .env file (see includes/env.php), not here.
require_once __DIR__ . '/../includes/env.php';
define('PAYSTACK_PUBLIC_KEY', env('PAYSTACK_PUBLIC_KEY', ''));
define('PAYSTACK_SECRET_KEY', env('PAYSTACK_SECRET_KEY', ''));
define('PAYSTACK_BASE_URL', 'https://api.paystack.co');

// Check Paystack's SSL certificate. XAMPP on a laptop often has no certificate
// bundle, so it is only skipped on localhost. On a real server it is always on.
define('PAYSTACK_VERIFY_SSL', !in_array($_SERVER['SERVER_NAME'] ?? 'localhost', ['localhost', '127.0.0.1', '::1'], true));
