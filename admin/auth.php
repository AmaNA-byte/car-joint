<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// admin/auth.php: included at the top of every admin page.

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../includes/admin_security.php';

// Must be logged in + admin role
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php');
    exit;
}

// Create DB connection for all admin pages
$database = new Database();
$db = $database->getConnection();

// Two-step login is required for admins.
//  - Not set up yet: every admin page sends them to the set-up page first.
//  - Set up, but this session never passed the code step: log in again.
$adminPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
if (!admin_has_2fa($db, (int)$_SESSION['user_id'])) {
    if ($adminPage !== 'two-factor.php') {
        header('Location: two-factor.php');
        exit;
    }
} elseif (empty($_SESSION['2fa_ok'])) {
    $_SESSION = [];
    session_regenerate_id(true);
    header('Location: ../login.php');
    exit;
}

// Audit log: record every change an admin submits (secrets are left out).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_audit($db, (string)($_POST['action'] ?? ($_POST['status'] ?? 'form submitted')), admin_audit_post_details());
}

// Helper
if (!function_exists('h')) {
    function h($v) {
        return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
    }
}
