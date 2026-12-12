<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'includes/functions.php';
require_once __DIR__ . '/includes/auth_layout.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/admin_security.php';

// Log errors, but never print them on the page (they can leak paths and SQL).
/**
 * ✅ If already logged in, redirect based on role
 */
if (isLoggedIn()) {
    $role = $_SESSION['role'] ?? 'buyer';

    if ($role === 'admin') {
        header("Location: admin/dashboard.php");
    } else {
        header("Location: index.php");
    }
    exit();
}

$errors = [];
$showResendLink = false;
$lockSeconds = 0;
$sessionExpired = !empty($_SESSION['session_expired']);
unset($_SESSION['session_expired']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = clean($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $remember = isset($_POST['remember']);

    if (empty($email) || !isValidEmail($email)) {
        $errors[] = "Valid email is required.";
    }

    if (empty($password)) {
        $errors[] = "Password is required.";
    }

    if (empty($errors)) {
        $database = new Database();
        $db = $database->getConnection();

        // Locked out? Stop before checking the password at all.
        $lockSeconds = rate_limit_check($db, 'login', $email);
    }

    if (empty($errors) && $lockSeconds > 0) {
        $errors[] = "Too many failed login attempts.";
    } elseif (empty($errors)) {
        $query = "SELECT * FROM users WHERE email = :email AND is_active = 1 LIMIT 1";
        $stmt = $db->prepare($query);
        $stmt->bindParam(':email', $email);
        $stmt->execute();

        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            if (password_verify($password, $user['password_hash'])) {
                rate_limit_clear($db, 'login', $email);

                // ✅ Check if email is verified
                if (!(int)$user['is_verified']) {
                    $errors[] = "Please verify your email before logging in.";
                    $showResendLink = true;
                } else {
                    // Admins with two-step login must also type their app code (login-2fa.php)
                    if ($user['role'] === 'admin' && admin_has_2fa($db, (int)$user['user_id'])) {
                        session_regenerate_id(true);
                        $_SESSION['pending_2fa'] = ['user_id' => (int)$user['user_id'], 'remember' => $remember, 'at' => time()];
                        header("Location: login-2fa.php");
                        exit();
                    }

                    login_finish_session($user, $remember);
                    if ($user['role'] === 'admin') {
                        admin_audit($db, 'login (password only, two-step not set up yet)', [], (int)$user['user_id'], $user['email']);
                        header("Location: admin/dashboard.php");   // admin/auth.php sends them to set up two-step login
                    } else {
                        header("Location: index.php");
                    }
                    exit();
                }

            } else {
                rate_limit_record($db, 'login', $email);
                $errors[] = "Invalid email or password.";
            }
        } else {
            rate_limit_record($db, 'login', $email);
            $errors[] = "Invalid email or password.";
        }

        // That failure may have just triggered a lock: say so straight away.
        if (!empty($errors) && !$showResendLink) {
            $lockSeconds = rate_limit_check($db, 'login', $email);
            if ($lockSeconds > 0) {
                $errors = ["Too many failed login attempts."];
            }
        }
    }
}
?>
<?php auth_header('Log in', 'Welcome back', 'Log in to your account to buy cars and track your orders.'); ?>

<?php if ($sessionExpired && empty($errors)): ?>
    <div class="alert alert-warning"><?php echo store_icon('info', 18); ?><div>You were logged out after 30 minutes of inactivity. Please log in again.</div></div>
<?php endif; ?>

<?php
auth_errors($errors ?? [], $lockSeconds > 0
    ? rate_limit_countdown_html($lockSeconds)
    : (!empty($showResendLink)
        ? '<div style="margin-top:0.4rem;"><a href="resend-verification.php">Resend verification email</a></div>' : ''));
?>

<form method="POST" id="loginForm" novalidate>
    <?php auth_field('Email address', 'mail', 'type="email" name="email" placeholder="you@example.com" autocomplete="email" required value="' . htmlspecialchars($_COOKIE['user_email'] ?? ($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') . '"'); ?>
    <?php auth_field('Password', 'lock', 'type="password" name="password" placeholder="Your password" autocomplete="current-password" required'); ?>

    <div class="form-inline">
        <label class="checkbox">
            <input type="checkbox" name="remember" <?php echo isset($_COOKIE['user_email']) ? 'checked' : ''; ?>>
            Remember me
        </label>
        <a href="forgot-password.php">Forgot password?</a>
    </div>

    <button type="submit" class="btn btn-primary" data-lock-button>Log in <?php echo store_icon('arrow', 18); ?></button>
</form>

<div class="divider">New to <?php echo store_e(STORE_NAME); ?>?</div>
<div class="form-footer"><a href="register.php">Create a free account</a></div>

<?php auth_footer(); ?>
