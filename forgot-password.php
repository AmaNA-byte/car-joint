<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
require_once 'config/database.php';
require_once 'includes/functions.php';
require_once __DIR__ . '/includes/auth_layout.php';
require_once __DIR__ . '/includes/rate_limit.php';

$errors = [];
$success = "";
$lockSeconds = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = clean($_POST['email'] ?? '');
    
    if (empty($email) || !isValidEmail($email)) {
        $errors[] = "Valid email is required";
    }
    
    if (empty($errors)) {
        $database = new Database();
        $db = $database->getConnection();

        // Limit how often emails can be requested, per address and per IP.
        $lockSeconds = rate_limit_check($db, 'password_reset', $email);
        if ($lockSeconds > 0) {
            $errors[] = "Too many requests.";
        }
    }

    if (empty($errors)) {
        rate_limit_record($db, 'password_reset', $email);

        $query = "SELECT user_id, first_name FROM users WHERE email = :email";
        $stmt = $db->prepare($query);
        $stmt->bindParam(':email', $email);
        $stmt->execute();
        
        if ($stmt->rowCount() === 1) {
            $user = $stmt->fetch();
            $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            // One live code per user: drop older ones, save the new one for 1 hour
            $db->prepare("DELETE FROM password_resets WHERE user_id = :uid")
               ->execute([':uid' => $user['user_id']]);
            $db->prepare("INSERT INTO password_resets (user_id, code, expires_at) VALUES (:uid, :code, NOW() + INTERVAL 1 HOUR)")
               ->execute([':uid' => $user['user_id'], ':code' => $code]);

            $emailBody = getPasswordResetEmailTemplate(htmlspecialchars($user['first_name'], ENT_QUOTES, 'UTF-8'), $code);
            sendEmail($email, "Reset your password - Car Joint", $emailBody);
        }

        // Same response whether or not the email exists, so nobody can test
        // which addresses have accounts.
        $_SESSION['reset_email'] = $email;
        header("Location: reset-password.php?sent=1");
        exit();
    }
}
?>
<?php auth_header('Forgot password', 'Forgot your password?', 'Enter the email you signed up with and we\'ll email you a 6-digit code to reset it.'); ?>

<?php auth_errors($errors ?? [], $lockSeconds > 0 ? rate_limit_countdown_html($lockSeconds) : ''); ?>
<?php auth_success($success ?? ''); ?>

<form method="POST">
    <?php auth_field('Email address', 'mail', 'type="email" name="email" placeholder="you@example.com" autocomplete="email" required'); ?>
    <button type="submit" class="btn btn-primary" data-lock-button>Send reset code</button>
</form>

<div class="divider">Remembered it?</div>
<div class="form-footer"><a href="reset-password.php">I already have a code</a> · <a href="login.php">Back to log in</a></div>

<?php auth_footer(); ?>
