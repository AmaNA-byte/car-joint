<?php
/**
 * Reads secrets (database password, email password, Paystack keys) from a
 * private .env file that lives OUTSIDE the web folder, so the web server can
 * never send it to a visitor, even if it is misconfigured.
 *
 * Where the file is:
 *   1. the CARJOINT_ENV environment variable, if the server sets it, else
 *   2. <the folder that contains htdocs>/car_hub_private/.env
 *
 * Format: one KEY="value" per line; lines starting with # are comments.
 */
if (!function_exists('env')) {
    function env(string $key, ?string $default = null): ?string {
        static $vals = null;
        if ($vals === null) {
            $vals = [];
            $file = getenv('CARJOINT_ENV') ?: dirname(__DIR__, 3) . '/car_hub_private/.env';
            if (is_readable($file)) {
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                    [$k, $v] = array_map('trim', explode('=', $line, 2));
                    if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = substr($v, 1, -1);
                    $vals[$k] = $v;
                }
            } else {
                error_log('Car Joint: private settings file not found at ' . $file);
            }
        }
        $real = getenv($key);   // a real server environment variable wins
        if ($real !== false && $real !== '') return $real;
        return $vals[$key] ?? $default;
    }
}
