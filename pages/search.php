<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Search now lives on the cars page; keep this URL working for old links.
$q = trim($_GET['q'] ?? '');
header('Location: ../cars.php' . ($q !== '' ? '?q=' . urlencode($q) : ''));
exit;
