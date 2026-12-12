<?php
// Database connection. The login details live in the private .env file (see includes/env.php).
// The site connects as `car_hub_app`, a user that can only read and change the car_hub
// database: it cannot drop tables or see any other database.
require_once __DIR__ . '/../includes/env.php';

class Database {
    public $conn;

    public function getConnection() {
        $this->conn = null;
        try {
            // Hosted databases (e.g. Aiven) use their own port and require an encrypted connection:
            // set DB_PORT and DB_SSL_CA (path to the provider's CA certificate) in .env. Locally both stay empty.
            $options = [];
            if (env('DB_SSL_CA', '') !== '') {
                $options[PDO::MYSQL_ATTR_SSL_CA] = env('DB_SSL_CA');
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
            $port = env('DB_PORT', '');
            $this->conn = new PDO(
                'mysql:host=' . env('DB_HOST', 'localhost') . ($port !== '' ? ';port=' . (int)$port : '') . ';dbname=' . env('DB_NAME', 'car_hub') . ';charset=utf8mb4',
                env('DB_USER', 'car_hub_app'),
                env('DB_PASS', ''),
                $options
            );
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // Never show the reason to visitors (it can include the user name and host)
            error_log('Database connection failed: ' . $e->getMessage());
            http_response_code(503);
            exit('Sorry, the site is temporarily unavailable. Please try again in a few minutes.');
        }
        return $this->conn;
    }
}
