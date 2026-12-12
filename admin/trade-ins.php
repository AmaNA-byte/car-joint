<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';
// Trade-in requests from trade-in.php: look at the car, send an offer, track the answer.

const TI_STATUS = ['new' => 'New', 'offer_sent' => 'Offer sent', 'accepted' => 'Accepted', 'declined' => 'Declined', 'closed' => 'Closed'];

if (($_POST['action'] ?? '') === 'update_tradein') {
    $id = (int)($_POST['trade_in_id'] ?? 0);
    $status = isset(TI_STATUS[$_POST['status'] ?? '']) ? $_POST['status'] : 'new';
    $offer = trim((string)($_POST['offer_amount'] ?? ''));
    $offer = $offer === '' ? null : max(0, (float)str_replace(',', '', $offer));
    if ($offer !== null && $status === 'new') $status = 'offer_sent';
    $db->prepare("UPDATE trade_ins SET status = :s, offer_amount = :o WHERE trade_in_id = :id")->execute([':s' => $status, ':o' => $offer, ':id' => $id]);
    header('Location: trade-ins.php?show=' . urlencode($_GET['show'] ?? 'open') . '#ti' . $id);
    exit;
}

$show = in_array($_GET['show'] ?? '', ['open', 'all'], true) ? $_GET['show'] : 'open';
$rows = [];
try {
    $rows = $db->query("SELECT t.*, c.brand AS want_brand, c.model AS want_model, c.trim_level AS want_trim, c.price AS want_price
                        FROM trade_ins t LEFT JOIN cars c ON c.car_id = t.car_id
                        " . ($show === 'open' ? "WHERE t.status IN ('new','offer_sent')" : '') . "
                        ORDER BY t.status = 'new' DESC, t.trade_in_id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) { error_log('trade-ins: ' . $e->getMessage()); }
$conditions = ['excellent' => 'Excellent', 'good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor'];
$accidents  = ['none' => 'No accidents', 'minor' => 'Minor accident, repaired', 'major' => 'Major accident'];

admin_header('Trade-ins', 'tradeins');
?>
<div class="page-head">
    <div>
        <h1 class="page-title">Trade-ins</h1>
        <p class="page-subtitle">Cars customers want to trade in. Call or email them, enter your offer, then record their answer.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-sm <?php echo $show === 'open' ? 'btn-primary' : 'btn-secondary'; ?>" href="?show=open">Open</a>
        <a class="btn btn-sm <?php echo $show === 'all' ? 'btn-primary' : 'btn-secondary'; ?>" href="?show=all">All</a>
    </div>
</div>

<?php if (!$rows): ?>
    <?php store_empty('compare', 'No trade-in requests', 'Requests from the "Trade in your car" page will appear here.'); ?>
<?php else: ?>
<div class="ti-list">
    <?php foreach ($rows as $t): ?>
        <section class="card ti-card" id="ti<?php echo (int)$t['trade_in_id']; ?>">
            <div class="ti-top">
                <div>
                    <h2><?php echo store_e($t['year'] . ' ' . $t['make'] . ' ' . $t['model']); ?></h2>
                    <div class="ti-facts">
                        <span><?php echo number_format((int)$t['mileage']); ?> km</span>
                        <?php if ($t['fuel']): ?><span><?php echo store_e(store_label($t['fuel'])); ?></span><?php endif; ?>
                        <?php if ($t['transmission']): ?><span><?php echo store_e(store_label($t['transmission'])); ?></span><?php endif; ?>
                        <span>Condition: <?php echo store_e($conditions[$t['car_condition']] ?? $t['car_condition']); ?></span>
                        <span class="<?php echo $t['accidents'] === 'none' ? '' : 'is-warn'; ?>"><?php echo store_e($accidents[$t['accidents']] ?? $t['accidents']); ?></span>
                    </div>
                </div>
                <?php echo store_status_badge(TI_STATUS[$t['status']] ?? $t['status']); ?>
            </div>
            <?php if ($t['notes']): ?><p class="ti-notes"><?php echo nl2br(store_e($t['notes'])); ?></p><?php endif; ?>
            <div class="ti-bottom">
                <div class="ti-who">
                    <strong><?php echo store_e($t['name']); ?></strong> ·
                    <a href="tel:<?php echo store_e(preg_replace('/[^\d+]/', '', $t['phone'])); ?>"><?php echo store_e($t['phone']); ?></a> ·
                    <a href="mailto:<?php echo store_e($t['email']); ?>?subject=<?php echo rawurlencode('Your trade-in offer from ' . STORE_NAME); ?>"><?php echo store_e($t['email']); ?></a>
                    <br><small class="muted">Sent <?php echo store_e(admin_date($t['created_at'])); ?><?php if ($t['want_brand']): ?> · wants to buy <a href="../car-details.php?id=<?php echo (int)$t['car_id']; ?>" target="_blank"><?php echo store_e(trim($t['want_brand'] . ' ' . $t['want_model'] . ' ' . $t['want_trim'])); ?></a> (<?php echo store_price($t['want_price']); ?>)<?php endif; ?></small>
                </div>
                <form method="post" class="tf-form">
                    <input type="hidden" name="action" value="update_tradein">
                    <input type="hidden" name="trade_in_id" value="<?php echo (int)$t['trade_in_id']; ?>">
                    <label class="sr-only" for="o<?php echo (int)$t['trade_in_id']; ?>">Offer (₵)</label>
                    <input id="o<?php echo (int)$t['trade_in_id']; ?>" type="text" inputmode="decimal" name="offer_amount" placeholder="Offer ₵" style="width:9rem;" value="<?php echo $t['offer_amount'] !== null ? store_e(number_format((float)$t['offer_amount'], 0, '.', '')) : ''; ?>">
                    <select name="status" aria-label="Status"><?php foreach (TI_STATUS as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $t['status'] === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select>
                    <button class="btn btn-secondary btn-sm" type="submit">Save</button>
                </form>
            </div>
        </section>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php admin_footer(); ?>
