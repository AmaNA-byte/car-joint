<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // includes session, role check, $db, and h()
require_once __DIR__ . '/../includes/admin_layout.php';

// Filters
$roleFilter = $_GET['role'] ?? '';
$search     = trim($_GET['q'] ?? '');

$sql = "SELECT 
            user_id,
            first_name,
            last_name,
            email,
            phone_number,
            role,
            is_active,
            is_verified,
            created_at
        FROM users
        WHERE 1=1";
$params = [];

if ($roleFilter !== '') {
    $sql .= " AND role = :role";
    $params[':role'] = $roleFilter;
}

if ($search !== '') {
    $sql .= " AND (first_name LIKE :q OR last_name LIKE :q OR email LIKE :q)";
    $params[':q'] = "%{$search}%";
}

$sql .= " ORDER BY created_at DESC";

try {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    die("Users page DB error: " . h($e->getMessage()));
}
?>
<?php admin_header('Customers', 'users'); ?>

<h1 class="page-title">Users</h1>
<p class="page-subtitle">View all registered users and filter by role.</p>

<form method="get" class="filters">
    <div class="group">
        <label>Search (name/email)</label>
        <input type="text" name="q" value="<?php echo h($search); ?>" placeholder="e.g. ama, admin@...">
    </div>

    <div class="group">
        <label>Role</label>
        <select name="role">
            <option value="">Any</option>
            <?php foreach (['buyer','admin'] as $r): ?>
                <option value="<?php echo $r; ?>" <?php if ($roleFilter === $r) echo 'selected'; ?>>
                    <?php echo h($r); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <button class="btn" type="submit">Filter</button>
</form>

<section class="card">
    <?php if (empty($users)): ?>
        <p style="color:#9ca3af;">No users found.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Role</th>
                    <th>Active</th>
                    <th>Verified</th>
                    <th>Created</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><?php echo (int)$u['user_id']; ?></td>
                    <td><?php echo h(($u['first_name'] ?? '').' '.($u['last_name'] ?? '')); ?></td>
                    <td><?php echo h($u['email']); ?></td>
                    <td><?php echo h($u['phone_number']); ?></td>
                    <td><span class="badge"><?php echo h($u['role']); ?></span></td>
                    <td><?php echo ((int)$u['is_active'] === 1) ? 'Yes' : 'No'; ?></td>
                    <td><?php echo ((int)$u['is_verified'] === 1) ? 'Yes' : 'No'; ?></td>
                    <td><?php echo h($u['created_at']); ?></td>
                    <td><a href="user-views.php?id=<?php echo (int)$u['user_id']; ?>">View</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>


<?php admin_footer(); ?>
