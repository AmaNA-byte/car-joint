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
        $lockSeconds = rate_limit_check($db, 'resend_verification', $email);
        if ($lockSeconds > 0) {
            $errors[] = "Too many requests.";
        }
    }

    if (empty($errors)) {
        rate_limit_record($db, 'resend_verification', $email);

        // Check if user exists and is not verified
        $query = "SELECT user_id, first_name, is_verified 
                  FROM users 
                  WHERE email = :email AND is_active = 1";
        $stmt = $db->prepare($query);
        $stmt->bindParam(':email', $email);
        $stmt->execute();
        
        if ($stmt->rowCount() === 1) {
            $user = $stmt->fetch();
            
            if ($user['is_verified']) {
                $errors[] = "This email is already verified. You can login.";
            } else {
                try {
                    $db->beginTransaction();
                    
                    // Delete old tokens for this user
                    $query = "DELETE FROM email_verifications WHERE user_id = :user_id";
                    $stmt = $db->prepare($query);
                    $stmt->bindParam(':user_id', $user['user_id']);
                    $stmt->execute();
                    
                    // Generate a new 6-digit code
                    $verification_code = generateVerificationCode();
                    $expires_at = date('Y-m-d H:i:s', strtotime('+24 hours'));
                    
                    // Store new code
                    $query = "INSERT INTO email_verifications (user_id, code, expires_at)
                              VALUES (:user_id, :code, :expires_at)";
                    $stmt = $db->prepare($query);
                    $stmt->bindParam(':user_id', $user['user_id']);
                    $stmt->bindParam(':code', $verification_code);
                    $stmt->bindParam(':expires_at', $expires_at);
                    $stmt->execute();
                    
                    $db->commit();
                    
                    // Send email
                    $emailBody = getVerificationEmailTemplate($user['first_name'], $verification_code);
                    sendEmail($email, "Verify your Car Joint account", $emailBody);
                    
                    $success = "Verification email sent! Please check your inbox.";
                    
                } catch (Exception $e) {
                    $db->rollBack();
                    $errors[] = "Failed to send verification email. Please try again.";
                }
            }
        } else {
            // Don't reveal if email exists or not (security)
            $success = "If that email exists and is not verified, we've sent a verification link.";
        }
    }
}
?>
<?php auth_header('Resend verification', 'Resend verification code', 'Didn\'t get the email? Enter your address and we\'ll send a new 6-digit code.'); ?>

<?php auth_errors($errors ?? [], $lockSeconds > 0 ? rate_limit_countdown_html($lockSeconds) : ''); ?>
<?php auth_success($success ?? ''); ?>

<form method="POST">
    <?php auth_field('Email address', 'mail', 'type="email" name="email" placeholder="you@example.com" autocomplete="email" required'); ?>
    <button type="submit" class="btn btn-primary" data-lock-button>Send new code</button>
</form>

<div class="divider"></div>
<div class="form-footer"><a href="login.php">Back to log in</a></div>

<?php auth_footer(); ?>
