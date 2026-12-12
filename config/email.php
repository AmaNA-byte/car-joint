<?php
// Email settings. The values live in the private .env file (see includes/env.php), not here.
require_once __DIR__ . '/../includes/env.php';
define('MAIL_HOST',         env('MAIL_HOST', 'smtp.gmail.com'));
define('MAIL_PORT',         (int)env('MAIL_PORT', '587'));
define('MAIL_USERNAME',     env('MAIL_USERNAME', ''));
define('MAIL_PASSWORD',     env('MAIL_PASSWORD', ''));
define('MAIL_FROM_ADDRESS', env('MAIL_FROM_ADDRESS', ''));
define('MAIL_FROM_NAME',    env('MAIL_FROM_NAME', 'Car Joint'));
define('MAIL_ENCRYPTION',   env('MAIL_ENCRYPTION', 'tls'));
