<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// TEMPORARY (Dec 2026): shows the visitor their own address as the server sees it, to confirm the
// proxy rules for the login rate limits on Render. Delete this file once that is confirmed.
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo 'config built: ' . date('c', (int)@filemtime('/etc/apache2/sites-available/000-default.conf')) . "\n";
foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_PROTO'] as $k) {
    echo $k . ': ' . ($_SERVER[$k] ?? '-') . "\n";
}
