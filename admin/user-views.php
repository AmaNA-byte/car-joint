<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php';
require_once __DIR__ . '/../includes/admin_layout.php';
requireAdmin();

$userId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($userId <= 0) {
    die('Invalid user ID');
}

$success = '';
$errors  = [];

// handle updates (role, active)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newRole   = $_POST['role'] ?? '';
    $isActive  = isset($_POST['is_active']) ? 1 : 0;

    if ($userId === (int)$_SESSION['user_id']) {
        $errors[] = "You can't change your own role or switch off your own account here (it would lock you out). Ask another admin.";
    } elseif (!in_array($newRole, ['buyer', 'admin'], true)) {
        $errors[] = 'Choose a valid role.';
    } else {
        try {
            $sql = "UPDATE users SET role = :role, is_active = :active, updated_at = NOW()
                    WHERE user_id = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute([
                ':role'   => $newRole,
                ':active' => $isActive,
                ':id'     => $userId,
            ]);
            $success = 'User updated successfully.';
        } catch (Exception $e) {
            error_log('user-views: ' . $e->getMessage());
            $errors[] = 'Could not save the change. Please try again.';
        }
    }
}

// load user
$sql = "SELECT user_id, first_name, last_name, email, phone_number, role, is_active, is_verified, created_at, updated_at
        FROM users
        WHERE user_id = :id";
$stmt = $db->prepare($sql);
$stmt->execute([':id' => $userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    die('User not found');
}
?>
<?php admin_header('Customer details', 'users'); ?>

<h1 class="page-title">User #<?php echo (int)$user['user_id']; ?></h1>
<p class="page-subtitle"><?php echo h($user['first_name'].' '.$user['last_name']); ?></p>

<?php if ($errors): ?>
    <div class="alert alert-error">
        <?php foreach ($errors as $e) echo h($e)."<br>"; ?>
    </div>
<?php endif; ?>

<?php if ($success): ?>
    <div class="alert alert-success"><?php echo h($success); ?></div>
<?php endif; ?>

<section class="card">
    <h2>Account details</h2>
    <p><strong>Email:</strong> <?php echo h($user['email']); ?></p>
    <p><strong>Phone:</strong> <?php echo h($user['phone_number']); ?></p>
    <p><strong>Created:</strong> <?php echo h($user['created_at']); ?></p>
    <p><strong>Last updated:</strong> <?php echo h($user['updated_at']); ?></p>
</section>

<section class="card">
    <h2>Admin controls</h2>
    <form method="post">
        <div class="form-group">
            <label>Role</label>
            <select name="role">
                <?php foreach (['buyer','admin'] as $r): ?>
                    <option value="<?php echo $r; ?>" <?php if ($user['role'] === $r) echo 'selected'; ?>>
                        <?php echo ucfirst(str_replace('_',' / ',$r)); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" name="is_active" <?php if ($user['is_active']) echo 'checked'; ?>>
                Account is active
            </label>
        </div>
        <button class="btn" type="submit">Save changes</button>
    </form>
</section>


<?php admin_footer(); ?>
