<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// dashboard/profile.php
require_once '../config/database.php';
require_once __DIR__ . '/../includes/store.php';
require_once '../config/session.php';
require_once __DIR__ . '/../includes/functions.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$currentUserId = (int) $_SESSION['user_id'];
$db = (new Database())->getConnection();

$errors  = [];
$success = '';

function h($v) { return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name  = trim($_POST['last_name'] ?? '');

    if ($first_name === '') {
        $errors[] = "First name is required.";
    }

    if (empty($errors)) {
        try {
            $sql  = "UPDATE users SET first_name = :fn, last_name = :ln WHERE user_id = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute([
                ':fn' => $first_name,
                ':ln' => $last_name,
                ':id' => $currentUserId,
            ]);
            $success = "Profile updated successfully.";
        } catch (Exception $e) {
            error_log("profile: " . $e->getMessage());
            $errors[] = "Something went wrong on our side. Please try again.";
        }
    }
}

// Handle password change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $currentPassword = $_POST['current_password'] ?? '';
    $newPassword     = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    $policyErrors = passwordPolicyErrors($newPassword, $_SESSION['email'] ?? '');
    if ($policyErrors) {
        $errors = array_merge($errors, $policyErrors);
    } elseif ($newPassword !== $confirmPassword) {
        $errors[] = "New passwords do not match.";
    } else {
        try {
            $sql  = "SELECT password_hash FROM users WHERE user_id = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute([':id' => $currentUserId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || !password_verify($currentPassword, $row['password_hash'])) {
                $errors[] = "Current password is incorrect.";
            } else {
                $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
                $sql  = "UPDATE users SET password_hash = :ph WHERE user_id = :id";
                $stmt = $db->prepare($sql);
                $stmt->execute([
                    ':ph' => $newHash,
                    ':id' => $currentUserId,
                ]);
                $success = "Password changed successfully.";
            }
        } catch (Exception $e) {
            error_log('Password change failed: ' . $e->getMessage());
            $errors[] = "Something went wrong. Please try again.";
        }
    }
}

// Reload user data
$user = null;
try {
    $sql = "SELECT first_name, last_name, email, role, created_at
            FROM users
            WHERE user_id = :id";
    $stmt = $db->prepare($sql);
    $stmt->execute([':id' => $currentUserId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $user = null;
}
?>
<?php store_header('My profile', 'profile', ['body_class' => 'account']); ?>

    <?php store_account_tabs('profile'); ?>
    <h1 class="page-title">My profile</h1>
    <p class="page-subtitle">Update your details and change your password.</p>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-error">
            <?php foreach ($errors as $e) echo h($e)."<br>"; ?>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="alert alert-success">
            <?php echo h($success); ?>
        </div>
    <?php endif; ?>

    <section class="card">
        <h2>Profile information</h2>
        <form method="post">
            <input type="hidden" name="update_profile" value="1">
            <div class="form-group">
                <label>First name</label>
                <input type="text" name="first_name" value="<?php echo h($user['first_name'] ?? ''); ?>" required>
            </div>
            <div class="form-group">
                <label>Last name</label>
                <input type="text" name="last_name" value="<?php echo h($user['last_name'] ?? ''); ?>">
            </div>
            <div class="form-group">
                <label>Email (read-only)</label>
                <input type="email" value="<?php echo h($user['email'] ?? ''); ?>" disabled>
            </div>
            <button type="submit" class="btn btn-primary">Save changes</button>
        </form>
    </section>

    <section class="card">
        <h2>Change password</h2>
        <form method="post">
            <input type="hidden" name="change_password" value="1">
            <div class="form-group">
                <label>Current password</label>
                <input type="password" name="current_password" required>
            </div>
            <div class="form-group">
                <label>New password</label>
                <input type="password" name="new_password" required>
            </div>
            <div class="form-group">
                <label>Confirm new password</label>
                <input type="password" name="confirm_password" required>
            </div>
            <button type="submit" class="btn btn-secondary">Update password</button>
        </form>
    </section>


<?php store_footer(); ?>
