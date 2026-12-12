<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/../includes/store.php';
http_response_code(404);
store_header('Page not found');
store_empty('search', 'Page not found', "The page you're looking for doesn't exist or may have been moved.", 'index.php', 'Back to home');
store_footer();
