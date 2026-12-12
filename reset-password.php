<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
require_once 'config/database.php';
require_once 'includes/functions.php';
require_once __DIR__ . '/includes/auth_layout.php';

// A code is wrong-guessed at most this many times, then it is thrown away.
const RESET_MAX_ATTEMPTS = 5;

$errors = [];
$success = "";
$email = $_SESSION['reset_email'] ?? '';
$notice = isset($_GET['sent']) ? "If that email has an account, we've sent a 6-digit code to it. It expires in 1 hour." : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $notice = '';

    if (!isValidEmail($email)) {
        $errors[] = "Enter the email address you requested the code for.";
    }
    if (strlen($code) !== 6) {
        $errors[] = "Enter the 6-digit code from the email.";
    }
    foreach (passwordPolicyErrors($password, $email) as $pe) {
        $errors[] = $pe;
    }
    if ($password !== $confirm_password) {
        $errors[] = "Passwords do not match.";
    }

    if (empty($errors)) {
        $db = (new Database())->getConnection();

        // The user's live code: not used, not expired, not guessed too often
        $stmt = $db->prepare("SELECT pr.id, pr.code, pr.attempts, u.user_id
                              FROM users u
                              JOIN password_resets pr ON pr.user_id = u.user_id
                              WHERE u.email = :email AND pr.is_used = 0 AND pr.expires_at > NOW()
                              ORDER BY pr.id DESC LIMIT 1");
        $stmt->execute([':email' => $email]);
        $reset = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$reset || (int)$reset['attempts'] >= RESET_MAX_ATTEMPTS) {
            $errors[] = "This code has expired or is no longer valid. Please request a new one.";
        } elseif (!hash_equals($reset['code'], $code)) {
            $db->prepare("UPDATE password_resets SET attempts = attempts + 1 WHERE id = :id")
               ->execute([':id' => $reset['id']]);
            $left = RESET_MAX_ATTEMPTS - (int)$reset['attempts'] - 1;
            $errors[] = $left > 0
                ? "That code is incorrect. You have {$left} " . ($left === 1 ? 'try' : 'tries') . " left."
                : "That code is incorrect. Please request a new one.";
        } else {
            try {
                $db->beginTransaction();
                $db->prepare("UPDATE users SET password_hash = :ph WHERE user_id = :uid")
                   ->execute([':ph' => password_hash($password, PASSWORD_DEFAULT), ':uid' => $reset['user_id']]);
                // Codes work only once
                $db->prepare("DELETE FROM password_resets WHERE user_id = :uid")
                   ->execute([':uid' => $reset['user_id']]);
                $db->commit();

                unset($_SESSION['reset_email']);
                $success = "Your password has been changed. You can now log in with your new password.";
            } catch (Exception $e) {
                $db->rollBack();
                error_log('Password reset failed: ' . $e->getMessage());
                $errors[] = "Something went wrong. Please try again.";
            }
        }
    }
}
?>
<?php auth_header('Reset password', 'Choose a new password', 'Enter the code we emailed you and pick a new password.'); ?>

<?php auth_errors($errors, strpos(implode(' ', $errors), 'request a new one') !== false
    ? '<div style="margin-top:0.4rem;"><a href="forgot-password.php">Send me a new code</a></div>' : ''); ?>
<?php auth_success($notice); ?>

<?php if ($success !== ''): ?>
    <?php auth_success($success, ' <a href="login.php">Log in now</a>'); ?>
<?php else: ?>
    <form method="POST" novalidate>
        <?php auth_field('Email address', 'mail', 'type="email" name="email" placeholder="you@example.com" autocomplete="email" required value="' . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') . '"'); ?>
        <?php auth_field('6-digit code', 'lock', 'type="text" name="code" placeholder="123456" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required'); ?>
        <?php auth_field('New password', 'lock', 'type="password" id="password" name="password" placeholder="At least 8 characters" autocomplete="new-password" required minlength="8"',
            '<div class="password-strength"><div class="password-strength-bar" id="strengthBar"></div></div><small id="strengthText"></small>'); ?>
        <?php auth_field('Confirm new password', 'lock', 'type="password" name="confirm_password" placeholder="Type it again" autocomplete="new-password" required minlength="8"'); ?>
        <button type="submit" class="btn btn-primary">Reset password</button>
    </form>
<?php endif; ?>

<div class="divider"></div>
<div class="form-footer"><a href="forgot-password.php">Didn't get a code?</a> · <a href="login.php">Back to log in</a></div>

<?php auth_footer(); ?>
