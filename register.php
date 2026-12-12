<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'includes/functions.php';
require_once __DIR__ . '/includes/auth_layout.php';
require_once __DIR__ . '/includes/countries.php';
require_once __DIR__ . '/includes/rate_limit.php';

if (isLoggedIn()) {
    header("Location: index.php");
    exit();
}

$errors = [];
$success = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $first_name = clean($_POST['first_name']);
    $last_name = clean($_POST['last_name']);
    $email = clean($_POST['email']);
    $phone_country = strtoupper(trim($_POST['phone_country'] ?? 'GH'));
    [$phone_number, $phoneError] = phone_international($phone_country, $_POST['phone_number'] ?? '');
    $password = $_POST['password'];
    $confirm_password = $_POST['confirm_password'];
    $role = 'buyer'; // customers can only buy; cars are added by the admin

    // Validation
    if (empty($first_name)) $errors[] = "First name is required";
    if (empty($last_name)) $errors[] = "Last name is required";
    if (empty($email) || !isValidEmail($email)) $errors[] = "Valid email is required";
    foreach (passwordPolicyErrors($password, $email) as $pe) $errors[] = $pe;
    if ($password !== $confirm_password) $errors[] = "Passwords do not match";
    if ($phoneError) $errors[] = $phoneError;

    // Spam and flood protection: bots fill the hidden field; at most 3 sign-ups per
    // email and 5 per network (IP) an hour.
    if (empty($errors)) {
        if (honeypot_tripped()) {
            $errors[] = "Registration failed. Please try again.";
        } else {
            $wait = rate_limit_form((new Database())->getConnection(), 'register', $email, 3, 5, 3600);
            if ($wait > 0) $errors[] = "Too many sign-up attempts. Please try again in " . ceil($wait / 60) . " minutes.";
        }
    }

    // Check if email exists
    if (empty($errors)) {
        try {
            $database = new Database();
            $db = $database->getConnection();

            if (!$db) {
                $errors[] = "Database connection failed";
            } else {
                $query = "SELECT user_id FROM users WHERE email = :email";
                $stmt = $db->prepare($query);
                $stmt->bindParam(':email', $email);
                $stmt->execute();

                if ($stmt->rowCount() > 0) {
                    $errors[] = "Email already registered";
                }
            }
        } catch (PDOException $e) {
            error_log("register: " . $e->getMessage());
            $errors[] = "Something went wrong on our side. Please try again.";
        }
    }

    // Register user
    if (empty($errors)) {
        $password_hash = password_hash($password, PASSWORD_DEFAULT);

        try {
            $db->beginTransaction();

            // Insert user
            $query = "INSERT INTO users
                      (email, password_hash, first_name, last_name, phone_number, `role`, is_active, is_verified)
                      VALUES
                      (:email, :password_hash, :first_name, :last_name, :phone_number, :role, 1, 0)";

            $stmt = $db->prepare($query);
            $stmt->bindParam(':email', $email);
            $stmt->bindParam(':password_hash', $password_hash);
            $stmt->bindParam(':first_name', $first_name);
            $stmt->bindParam(':last_name', $last_name);
            $stmt->bindParam(':phone_number', $phone_number);
            $stmt->bindParam(':role', $role);

            if (!$stmt->execute()) {
                throw new Exception("Failed to insert user");
            }

            $user_id = $db->lastInsertId();

            // Generate 6-digit code
            $verification_code = generateVerificationCode();
            $expires_at = date('Y-m-d H:i:s', strtotime('+24 hours'));

            // Store code
            $query = "INSERT INTO email_verifications (user_id, code, expires_at)
                      VALUES (:user_id, :code, :expires_at)";
            $stmt = $db->prepare($query);
            $stmt->bindParam(':user_id', $user_id);
            $stmt->bindParam(':code', $verification_code);
            $stmt->bindParam(':expires_at', $expires_at);

            if (!$stmt->execute()) {
                throw new Exception("Failed to store verification code");
            }

            $db->commit();

            // Send email
            $emailBody = getVerificationEmailTemplate($first_name, $verification_code);
            $emailSent = sendEmail($email, "Verify your Car Joint account", $emailBody);

            if (!$emailSent) {
                // Still successful, but warn about email
                $_SESSION['verify_email'] = $email;
                $_SESSION['verification_warning'] = "Account created but email failed to send. Contact support for your verification code.";
                header("Location: verify-email.php");
                exit();
            }

            // Redirect to verification page
            $_SESSION['verify_email'] = $email;
            header("Location: verify-email.php");
            exit();

        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log("register: " . $e->getMessage());
            $errors[] = "Registration failed. Please try again.";
        }
    }
}

function h($v) {
    return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
}
?>
<?php auth_header('Create account', 'Create your account', 'It only takes a minute. You\'ll get a 6-digit code by email to verify your account.'); ?>

<?php auth_errors($errors ?? []); ?>
<?php auth_success($success ?? ''); ?>

<form method="POST" id="registerForm">
    <?php echo honeypot_field(); ?>
    <div class="field-row">
        <?php auth_field('First name', 'user', 'type="text" name="first_name" autocomplete="given-name" required value="' . h($_POST['first_name'] ?? '') . '"'); ?>
        <?php auth_field('Last name', 'user', 'type="text" name="last_name" autocomplete="family-name" required value="' . h($_POST['last_name'] ?? '') . '"'); ?>
    </div>
    <?php auth_field('Email address', 'mail', 'type="email" name="email" placeholder="you@example.com" autocomplete="email" required value="' . h($_POST['email'] ?? '') . '"'); ?>
    <?php
    $selCountry = strtoupper($_POST['phone_country'] ?? 'GH');
    if (!isset(PHONE_COUNTRIES[$selCountry])) $selCountry = 'GH';
    ?>
    <div class="field">
        <label for="phone">Phone number (optional)</label>
        <div class="phone-row">
            <div class="country-pick">
                <span class="country-face" aria-hidden="true">
                    <span data-country-flag><?php echo country_flag($selCountry); ?></span>
                    <span data-country-code>+<?php echo h(PHONE_COUNTRIES[$selCountry][1]); ?></span>
                    <?php echo store_icon('chevron', 14); ?>
                </span>
                <select name="phone_country" aria-label="Country code" data-country-select>
                    <?php foreach (PHONE_COUNTRIES as $iso => [$name, $code]): ?>
                        <option value="<?php echo h($iso); ?>" data-flag="<?php echo country_flag($iso); ?>" data-code="+<?php echo h($code); ?>"<?php echo $iso === $selCountry ? ' selected' : ''; ?>>
                            <?php echo country_flag($iso) . ' ' . h($name) . ' (+' . h($code) . ')'; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="input-wrap">
                <?php echo store_icon('phone', 18); ?>
                <input id="phone" type="tel" name="phone_number" placeholder="e.g. 24 123 4567" autocomplete="tel-national" inputmode="tel" value="<?php echo h($_POST['phone_number'] ?? ''); ?>">
            </div>
        </div>
        <span class="hint">Pick your country, then type your number. A leading 0 is fine.</span>
    </div>
    <?php auth_field('Password', 'lock', 'type="password" id="password" name="password" placeholder="At least 8 characters" autocomplete="new-password" required minlength="8"',
        '<div class="password-strength"><div class="password-strength-bar" id="strengthBar"></div></div><small id="strengthText"></small>'); ?>
    <?php auth_field('Confirm password', 'lock', 'type="password" name="confirm_password" placeholder="Type it again" autocomplete="new-password" required minlength="8"'); ?>

    <button type="submit" class="btn btn-primary" style="margin-top:0.4rem;">Create account <?php echo store_icon('arrow', 18); ?></button>
    <p class="hint" style="text-align:center;margin-top:0.8rem;">By creating an account you agree to our <a href="pages/terms.php">Terms</a> and <a href="pages/privacy.php">Privacy policy</a>.</p>
</form>

<div class="divider">Already have an account?</div>
<div class="form-footer"><a href="login.php">Log in instead</a></div>

<?php auth_footer(); ?>
