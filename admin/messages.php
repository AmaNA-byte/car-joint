<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';
// Messages customers sent from the Contact page.

$notice = '';
if (($_POST['action'] ?? '') === 'set_status') {
    $status = in_array($_POST['status'] ?? '', ['new', 'replied', 'closed'], true) ? $_POST['status'] : 'new';
    $db->prepare("UPDATE contact_messages SET status = :s WHERE message_id = :id")->execute([':s' => $status, ':id' => (int)($_POST['message_id'] ?? 0)]);
    header('Location: messages.php' . (isset($_GET['show']) ? '?show=' . urlencode($_GET['show']) : ''));
    exit;
}

$show = in_array($_GET['show'] ?? '', ['new', 'replied', 'closed', 'all'], true) ? $_GET['show'] : 'new';
$rows = [];
$counts = ['new' => 0, 'replied' => 0, 'closed' => 0];
try {
    foreach ($db->query("SELECT status, COUNT(*) n FROM contact_messages GROUP BY status") as $r) $counts[$r['status']] = (int)$r['n'];
    $sql = "SELECT m.*, c.brand, c.model, c.trim_level, c.year FROM contact_messages m LEFT JOIN cars c ON c.car_id = m.car_id"
         . ($show === 'all' ? '' : ' WHERE m.status = :s') . " ORDER BY m.message_id DESC LIMIT 200";
    $stmt = $db->prepare($sql);
    $stmt->execute($show === 'all' ? [] : [':s' => $show]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    // Table is created by the contact page the first time someone writes in
}
$topics = ['car' => 'A car', 'testdrive' => 'Test drives', 'finance' => 'Finance', 'return' => 'Return request', 'order' => 'Order / payment',
           'licensing' => 'Licensing', 'general' => 'Something else'];

admin_header('Messages', 'messages');
?>
<h1 class="page-title">Messages</h1>
<p class="page-subtitle">Questions sent from the Contact page. Reply by email (click the address), then mark the message as replied.</p>

<div class="tf-form" style="margin-bottom:1rem;">
    <?php foreach (['new' => 'New', 'replied' => 'Replied', 'closed' => 'Closed', 'all' => 'All'] as $k => $label): ?>
        <a class="btn btn-sm <?php echo $show === $k ? 'btn-primary' : 'btn-secondary'; ?>" href="?show=<?php echo $k; ?>"><?php echo $label; ?><?php echo $k !== 'all' ? ' (' . $counts[$k] . ')' : ''; ?></a>
    <?php endforeach; ?>
</div>

<section class="card">
    <?php if (!$rows): ?>
        <p class="muted">No <?php echo $show === 'all' ? '' : $show . ' '; ?>messages.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead><tr><th>From</th><th>Message</th><th>Received</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $m):
                $subject = 'Re: your message to ' . STORE_NAME; ?>
                <tr class="<?php echo $m['status'] === 'new' ? 'msg-new' : ''; ?>">
                    <td style="min-width:180px;">
                        <strong><?php echo store_e($m['name']); ?></strong><br>
                        <a href="mailto:<?php echo store_e($m['email']); ?>?subject=<?php echo rawurlencode($subject); ?>"><?php echo store_e($m['email']); ?></a>
                        <?php if ($m['phone']): ?><br><small><?php echo store_e($m['phone']); ?></small><?php endif; ?>
                    </td>
                    <td>
                        <small class="muted"><?php echo store_e($topics[$m['topic']] ?? $m['topic']); ?></small>
                        <?php if ($m['car_id'] && $m['brand']): ?>
                            · <small><a href="../car-details.php?id=<?php echo (int)$m['car_id']; ?>" target="_blank"><?php echo store_e(trim($m['year'] . ' ' . $m['brand'] . ' ' . $m['model'] . ' ' . $m['trim_level'])); ?></a></small>
                        <?php endif; ?>
                        <p class="msg-text"><?php echo store_e($m['message']); ?></p>
                    </td>
                    <td style="white-space:nowrap;"><?php echo store_e(date('j M Y, H:i', strtotime($m['created_at']))); ?></td>
                    <td>
                        <form method="post" class="tf-form">
                            <input type="hidden" name="action" value="set_status">
                            <input type="hidden" name="message_id" value="<?php echo (int)$m['message_id']; ?>">
                            <select name="status" data-autosubmit aria-label="Status">
                                <?php foreach (['new' => 'New', 'replied' => 'Replied', 'closed' => 'Closed'] as $k => $label): ?>
                                    <option value="<?php echo $k; ?>"<?php echo $m['status'] === $k ? ' selected' : ''; ?>><?php echo $label; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<?php admin_footer(); ?>
