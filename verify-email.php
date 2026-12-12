<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'includes/functions.php';
require_once __DIR__ . '/includes/auth_layout.php';

// Check if email is set in session (from registration)
if (!isset($_SESSION['verify_email'])) {
    header("Location: login.php");
    exit();
}

$email = $_SESSION['verify_email'];
$errors = [];
$success = false;

// Check if there's a warning from registration
$warning = isset($_SESSION['verification_warning']) ? $_SESSION['verification_warning'] : '';
unset($_SESSION['verification_warning']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = clean($_POST['code']);

    if (empty($code)) {
        $errors[] = "Verification code is required";
    } else if (strlen($code) !== 6 || !ctype_digit($code)) {
        $errors[] = "Invalid code format. Must be 6 digits";
    }

    if (empty($errors)) {
        try {
            $database = new Database();
            $db = $database->getConnection();

            // Find user by email
            $query = "SELECT user_id, first_name FROM users WHERE email = :email";
            $stmt = $db->prepare($query);
            $stmt->bindParam(':email', $email);
            $stmt->execute();

            if ($stmt->rowCount() === 1) {
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                // Check verification code
                $query = "SELECT * FROM email_verifications
                          WHERE user_id = :user_id
                          AND code = :code
                          AND expires_at > NOW()
                          AND is_used = 0";
                $stmt = $db->prepare($query);
                $stmt->bindParam(':user_id', $user['user_id']);
                $stmt->bindParam(':code', $code);
                $stmt->execute();

                if ($stmt->rowCount() === 1) {
                    try {
                        $db->beginTransaction();

                        // Mark user as verified
                        $query = "UPDATE users SET is_verified = 1 WHERE user_id = :user_id";
                        $stmt = $db->prepare($query);
                        $stmt->bindParam(':user_id', $user['user_id']);
                        $stmt->execute();

                        // Mark code as used
                        $query = "UPDATE email_verifications SET is_used = 1 WHERE user_id = :user_id AND code = :code";
                        $stmt = $db->prepare($query);
                        $stmt->bindParam(':user_id', $user['user_id']);
                        $stmt->bindParam(':code', $code);
                        $stmt->execute();

                        $db->commit();

                        // Clear session
                        unset($_SESSION['verify_email']);

                        $success = true;

                    } catch (Exception $e) {
                        $db->rollBack();
                        error_log("verify-email: " . $e->getMessage());
                        $errors[] = "Verification failed. Please try again.";
                    }
                } else {
                    $errors[] = "Invalid or expired code. Please check your email or request a new code.";
                }
            } else {
                $errors[] = "User not found";
            }
        } catch (Exception $e) {
            error_log("verify-email: " . $e->getMessage());
            $errors[] = "Something went wrong on our side. Please try again.";
        }
    }
}

function h($v) {
    return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
}
?>
<?php if ($success): ?>
    <?php auth_header('Email verified', 'You\'re all set!', 'Your email has been verified. You can now log in and start shopping.'); ?>
    <div class="big-icon"><?php echo store_icon('check', 36); ?></div>
    <a href="login.php" class="btn btn-primary">Go to log in <?php echo store_icon('arrow', 18); ?></a>
<?php else: ?>
    <?php auth_header('Verify email', 'Check your email', 'We sent a 6-digit code to <span class="email-pill">' . h($email) . '</span>. Enter it below to verify your account.'); ?>

    <?php if (!empty($warning)): ?>
        <div class="alert alert-warning"><?php echo store_icon('info', 18); ?><div><?php echo h($warning); ?></div></div>
    <?php endif; ?>
    <?php auth_errors($errors ?? []); ?>

    <form method="POST" id="verifyForm">
        <div class="code-inputs">
            <?php for ($i = 0; $i < 6; $i++): ?>
                <input type="text" class="code-input" maxlength="1" pattern="[0-9]" required autocomplete="one-time-code" inputmode="numeric" aria-label="Digit <?php echo $i + 1; ?>">
            <?php endfor; ?>
        </div>
        <input type="hidden" name="code" id="fullCode">
        <button type="submit" class="btn btn-primary">Verify email</button>
    </form>

    <div class="divider">Didn't get the code?</div>
    <div class="form-footer"><a href="resend-verification.php">Resend code</a></div>

    <script>
    (function () {
        var inputs = document.querySelectorAll('.code-input');
        var form = document.getElementById('verifyForm');
        var full = document.getElementById('fullCode');
        function update() { full.value = Array.prototype.map.call(inputs, function (i) { return i.value; }).join(''); }
        inputs.forEach(function (input, index) {
            input.addEventListener('input', function () {
                this.value = this.value.replace(/\D/g, '').slice(0, 1);
                if (this.value && index < inputs.length - 1) inputs[index + 1].focus();
                update();
            });
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Backspace' && this.value === '' && index > 0) inputs[index - 1].focus();
            });
            input.addEventListener('paste', function (e) {
                e.preventDefault();
                var digits = (e.clipboardData.getData('text') || '').replace(/\D/g, '').slice(0, 6);
                digits.split('').forEach(function (d, i) { if (inputs[i]) inputs[i].value = d; });
                update();
                inputs[Math.min(digits.length, inputs.length - 1)].focus();
            });
        });
        form.addEventListener('submit', function (e) {
            update();
            if (full.value.length !== 6) { e.preventDefault(); alert('Please enter all 6 digits'); }
        });
        inputs[0].focus();
    })();
    </script>
<?php endif; ?>

<?php auth_footer(); ?>
