<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// The old account overview now lives on the orders page; keep this address working for old links.
header('Location: orders.php');
exit;
