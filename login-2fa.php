<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Second step of an admin login: the 6-digit code from the authenticator app.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth_layout.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/admin_security.php';

$pending = $_SESSION['pending_2fa'] ?? null;
// The password step is only good for 5 minutes
if (!$pending || time() - (int)$pending['at'] > 300) {
    unset($_SESSION['pending_2fa']);
    header('Location: login.php');
    exit;
}

$db = (new Database())->getConnection();
$userId = (int)$pending['user_id'];
$limitKey = '2fa:' . $userId;
$errors = [];
$lockSeconds = rate_limit_check($db, 'login', $limitKey);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $lockSeconds === 0) {
    $stmt = $db->prepare("SELECT * FROM users WHERE user_id = :id AND is_active = 1 AND role = 'admin'");
    $stmt->execute([':id' => $userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && admin_verify_code($db, $userId, (string)($_POST['code'] ?? ''))) {
        rate_limit_clear($db, 'login', $limitKey);
        login_finish_session($user, !empty($pending['remember']), true);
        admin_audit($db, 'login', [], $userId, $user['email']);
        header('Location: admin/dashboard.php');
        exit;
    }
    rate_limit_record($db, 'login', $limitKey);
    admin_audit($db, 'two-step code rejected', [], $userId, $user['email'] ?? '');
    $errors[] = 'That code is not right. Check the time on your phone and try the newest code.';
    $lockSeconds = rate_limit_check($db, 'login', $limitKey);
    if ($lockSeconds > 0) $errors = ['Too many wrong codes.'];
} elseif ($lockSeconds > 0) {
    $errors[] = 'Too many wrong codes.';
}

auth_header('Two-step login', 'Enter your code', 'Open your authenticator app and type the 6-digit code for Car Joint.');
auth_errors($errors, $lockSeconds > 0 ? rate_limit_countdown_html($lockSeconds) : '');
?>
<form method="POST" novalidate>
    <?php auth_field('6-digit code', 'lock', 'type="text" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" placeholder="123 456" required autofocus'); ?>
    <button type="submit" class="btn btn-primary" data-lock-button>Verify <?php echo store_icon('arrow', 18); ?></button>
</form>
<div class="form-footer"><a href="logout.php">Cancel and log out</a></div>
<p class="muted small" style="margin-top:1rem;">Lost your phone? Another admin can reset it under Admin → Two-step login, or whoever runs the server can.</p>
<?php auth_footer(); ?>
