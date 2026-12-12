<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';
// Read-only list of what admins did. Nothing here can be edited or deleted from the site.

$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 50;
$where = '';
$params = [];
if ($q !== '') {
    $where = "WHERE user_email LIKE :q OR action LIKE :q2 OR page LIKE :q3 OR details LIKE :q4 OR ip LIKE :q5";
    foreach ([':q', ':q2', ':q3', ':q4', ':q5'] as $k) $params[$k] = '%' . $q . '%';
}
$stmt = $db->prepare("SELECT COUNT(*) FROM admin_audit_log $where");
$stmt->execute($params);
$total = (int)$stmt->fetchColumn();
$stmt = $db->prepare("SELECT * FROM admin_audit_log $where ORDER BY log_id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

admin_header('Audit log', 'audit');
?>
<h1 class="page-title">Audit log</h1>
<p class="page-subtitle">Every change made in the admin panel: who did it, when, on which page and from which network address. Passwords and codes are never recorded.</p>

<form method="get" class="tf-form" style="margin-bottom:1rem;">
    <input type="search" name="q" value="<?php echo store_e($q); ?>" placeholder="Search by admin, action, page or IP" style="min-width:280px;">
    <button class="btn btn-secondary" type="submit">Search</button>
    <?php if ($q !== ''): ?><a href="audit-log.php">Clear</a><?php endif; ?>
</form>

<section class="card">
    <?php if (!$rows): ?>
        <p class="muted">Nothing recorded yet.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Page</th><th>Details</th><th>IP</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $d = json_decode((string)$r['details'], true); ?>
                <tr>
                    <td style="white-space:nowrap;"><?php echo store_e(date('j M Y, H:i', strtotime($r['created_at']))); ?></td>
                    <td><?php echo store_e($r['user_email']); ?></td>
                    <td><strong><?php echo store_e($r['action']); ?></strong></td>
                    <td><small><?php echo store_e($r['page']); ?></small></td>
                    <td><small class="audit-details"><?php
                        if (is_array($d)) foreach ($d as $k => $v) echo '<span><b>' . store_e($k) . ':</b> ' . store_e(is_scalar($v) ? (string)$v : json_encode($v)) . '</span> ';
                    ?></small></td>
                    <td><small><?php echo store_e($r['ip']); ?></small></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($total > $per): ?>
        <p class="muted small" style="margin-top:1rem;">
            Page <?php echo $page; ?> of <?php echo (int)ceil($total / $per); ?> ·
            <?php if ($page > 1): ?><a href="?<?php echo store_e(http_build_query(['q' => $q, 'page' => $page - 1])); ?>">Newer</a><?php endif; ?>
            <?php if ($page * $per < $total): ?><a href="?<?php echo store_e(http_build_query(['q' => $q, 'page' => $page + 1])); ?>">Older</a><?php endif; ?>
        </p>
    <?php endif; ?>
    <?php endif; ?>
</section>
<?php admin_footer(); ?>
