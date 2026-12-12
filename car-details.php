<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/includes/store.php';

$db = store_db();
$isLoggedIn = store_is_logged_in();

$carId = (int)($_GET['id'] ?? 0);

// Load the car (approved listings only; sold cars still show, but can't be bought)
$car = null;
$error = '';
if ($carId > 0) {
    try {
        $stmt = $db->prepare("
            SELECT c.car_id, c.model_id, c.version_id, c.extra_specs, c.brand, c.model, c.trim_level, c.year, c.price, c.mileage, c.`condition`, c.body_type,
                   c.doors, c.transmission, c.fuel_type, c.color, c.engine_size, c.description,
                   c.status, c.created_at,
                   b.slug AS brand_slug, m.slug AS model_slug,
                   v.name AS version_name, v.specs AS version_specs, v.datasheet_url
            FROM cars c
            LEFT JOIN car_models m ON m.model_id = c.model_id
            LEFT JOIN car_brands b ON b.brand_id = m.brand_id
            LEFT JOIN model_versions v ON v.version_id = c.version_id AND v.model_id = c.model_id
            WHERE c.car_id = :id AND c.approval_status = 'approved' AND c.status IN ('available', 'sold')
            LIMIT 1
        ");
        $stmt->execute([':id' => $carId]);
        $car = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) {
        $error = "We couldn't load this car right now. Please try again.";
    }
}

$images = [];
$inCart = false;
$similar = [];
$similarThumbs = [];
$siblings = [];

if ($car) {
    $images = store_car_gallery($db, $carId);

    if ($isLoggedIn) {
        try {
            $stmt = $db->prepare("
                SELECT 1 FROM cart_items ci
                JOIN shopping_cart sc ON sc.cart_id = ci.cart_id
                WHERE sc.user_id = :uid AND ci.item_type = 'car' AND ci.item_id = :id
                LIMIT 1
            ");
            $stmt->execute([':uid' => (int)$_SESSION['user_id'], ':id' => $carId]);
            $inCart = (bool)$stmt->fetchColumn();
        } catch (Exception $e) {}
    }

    // Every version of this model that's for sale (including this one), cheapest first – for the version switcher
    if (!empty($car['model_id'])) {
        try {
            $stmt = $db->prepare("SELECT c.car_id, c.trim_level, c.price FROM cars c
                                  WHERE " . STORE_CAR_FOR_SALE . " AND c.model_id = :mid ORDER BY c.price, c.car_id");
            $stmt->execute([':mid' => (int)$car['model_id']]);
            $siblings = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }

    try {
        // Other models of the same body type, closest in price first (other versions of this model are in the switcher)
        $stmt = $db->prepare("
            SELECT " . STORE_CAR_COLUMNS . "
            FROM cars c
            WHERE " . STORE_CAR_FOR_SALE . " AND c.car_id <> :id
              AND c.body_type = :bt AND (c.model_id IS NULL OR c.model_id <> :mid)
              AND c.car_id IN (SELECT MIN(c2.car_id) FROM cars c2 WHERE c2.status = 'available' AND c2.approval_status = 'approved'
                               GROUP BY COALESCE(c2.model_id, -c2.car_id))
            ORDER BY ABS(c.price - :price)
            LIMIT 4
        ");
        $stmt->execute([':id' => $carId, ':mid' => (int)$car['model_id'], ':bt' => $car['body_type'], ':price' => (float)$car['price']]);
        $similar = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $similarThumbs = store_car_thumbs($db, array_column($similar, 'car_id'));
    } catch (Exception $e) {}
}

$isAvailable = $car && $car['status'] === 'available';
// Free 48-hour hold
$userIdNow   = (int)($_SESSION['user_id'] ?? 0);
$hold        = $car ? store_car_reservation((int)$car['car_id']) : null;
$heldByMe    = $hold && (int)$hold['user_id'] === $userIdNow;
$heldByOther = $hold && !$heldByMe;
$reserveFlash = $_SESSION['reserve_flash'] ?? null;
unset($_SESSION['reserve_flash']);
// Finance estimate
$monthly   = $car ? store_monthly_estimate((float)$car['price']) : null;
$returnDays = (int)store_setting('return_days');
$isAdmin     = ($_SESSION['role'] ?? '') === 'admin';
$title       = $car ? store_car_title($car) : 'Car not found';
$brandHref   = $car && $car['brand_slug'] ? 'cars.php?brand=' . urlencode($car['brand_slug']) : '';
$modelHref   = $brandHref && $car['model_slug'] ? $brandHref . '&model=' . urlencode($car['model_slug']) : '';

store_header($title, $modelHref ? 'model:' . $car['brand_slug'] . '/' . $car['model_slug'] : 'cars');
?>

<?php if (!$car): ?>
    <?php if ($error): ?><div class="alert alert-error"><?php echo store_e($error); ?></div><?php endif; ?>
    <?php store_empty('car', 'This car is no longer available', 'It may have been sold or removed. Have a look at our other cars for sale.', 'cars.php', 'Browse cars'); ?>
<?php else: ?>

<nav class="breadcrumbs" aria-label="Breadcrumb">
    <a href="index.php">Home</a><span aria-hidden="true">/</span>
    <?php if ($brandHref): ?>
        <a href="<?php echo store_e($brandHref); ?>"><?php echo store_e($car['brand']); ?></a><span aria-hidden="true">/</span>
        <?php if ($modelHref): ?><a href="<?php echo store_e($modelHref); ?>"><?php echo store_e($car['model']); ?></a><span aria-hidden="true">/</span><?php endif; ?>
    <?php else: ?>
        <a href="cars.php">Cars</a><span aria-hidden="true">/</span>
    <?php endif; ?>
    <span><?php echo store_e($title); ?></span>
</nav>

<?php
$specGroups = store_car_specs($car, $car['version_id'] ? store_decode_specs($car['version_specs']) : null);
$groupMeta  = ['overview' => ['Overview', 'car']] + STORE_SPEC_GROUPS;
// Look up one spec value by its label (e.g. "Power")
$specVal = function (string $label) use ($specGroups): string {
    foreach ($specGroups as $rows) foreach ($rows as [$k, $v]) if (strcasecmp($k, $label) === 0 && $v !== '') return (string)$v;
    return '';
};
$shorten = fn(string $v, int $n = 26) => mb_strlen($v) > $n ? rtrim(mb_substr($v, 0, $n)) . '…' : $v;
$power = $specVal('Power');
if (preg_match('/^\s*([\d.,]+\s*(hp|kW|PS))/i', $power, $pm)) $power = $pm[1];
$keyFacts = array_filter([
    ['calendar', 'Year',      (string)(int)$car['year']],
    ['gauge',    'Mileage',   ($car['condition'] === 'new' || (int)$car['mileage'] === 0) ? 'New · 0 km' : number_format((int)$car['mileage']) . ' km'],
    ['fuel',     'Fuel',      store_label($car['fuel_type'])],
    ['gear',     'Gearbox',   store_label($car['transmission'])],
    ['road',     'Drive',     $shorten($specVal('Drive'))],
    ['spark',    'Power',     $shorten($power, 18)],
], fn($f) => $f[2] !== '' && $f[2] !== '0');
?>
<div class="detail-grid">
    <div class="detail-main">
        <div class="gallery-main" data-gallery>
            <?php if (!empty($images)): ?>
                <button type="button" class="gallery-open" data-gallery-open aria-label="Open photos full screen">
                    <img id="mainImage" src="<?php echo store_e(store_img_src($images[0])); ?>" alt="<?php echo store_e($title); ?>">
                </button>
                <?php if (count($images) > 1): ?>
                    <button type="button" class="gallery-nav gallery-prev" data-gallery-step="-1" aria-label="Previous photo"><?php echo store_icon('arrow-left', 20); ?></button>
                    <button type="button" class="gallery-nav gallery-next" data-gallery-step="1" aria-label="Next photo"><?php echo store_icon('arrow', 20); ?></button>
                    <span class="gallery-count"><span data-gallery-index>1</span> / <?php echo count($images); ?></span>
                <?php endif; ?>
                <button type="button" class="gallery-expand" data-gallery-open aria-label="View full screen"><?php echo store_icon('expand', 16); ?> Full screen</button>
            <?php else: ?>
                <span class="no-photo"><?php echo store_icon('car', 64); ?><small>Photos coming soon</small></span>
            <?php endif; ?>
            <?php if (!$isAvailable): ?><span class="chip chip-sold">Sold</span><?php endif; ?>
        </div>

        <?php if (count($images) > 1): ?>
            <div class="thumbs">
                <?php foreach ($images as $i => $img): ?>
                    <button type="button" class="<?php echo $i === 0 ? 'active' : ''; ?>" data-thumb="<?php echo $i; ?>" aria-label="Show photo <?php echo $i + 1; ?>">
                        <img src="<?php echo store_e(store_img_src($img)); ?>" alt="" loading="lazy">
                    </button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($keyFacts): ?>
            <ul class="key-facts">
                <?php foreach ($keyFacts as [$icon, $label, $val]): ?>
                    <li><?php echo store_icon($icon, 20); ?><span><small><?php echo store_e($label); ?></small><strong><?php echo store_e($val); ?></strong></span></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($monthly && $isAvailable):
            $dep = (float)store_setting('finance_deposit_pct'); $apr = (float)store_setting('finance_apr'); $termDefault = (int)store_setting('finance_term_months'); ?>
        <section class="card finance-calc" id="finance" data-finance data-price="<?php echo (float)$car['price']; ?>" data-apr="<?php echo $apr; ?>" data-min-dep="<?php echo $dep; ?>">
            <div class="card-head-row">
                <h2>Payment calculator</h2>
                <span class="muted small">Estimate only, not a finance offer</span>
            </div>
            <div class="finance-grid">
                <div class="finance-inputs">
                    <label for="fin-dep">Deposit <strong data-fin-dep-out></strong></label>
                    <input id="fin-dep" type="range" min="<?php echo $dep; ?>" max="80" step="5" value="<?php echo $dep; ?>" data-fin-dep>
                    <small class="muted">At least <?php echo (int)$dep; ?>% of the price</small>
                    <label for="fin-term" style="margin-top:0.9rem;">Pay over</label>
                    <div class="term-pills" role="radiogroup" aria-label="Term">
                        <?php foreach (store_finance_terms() as $t): ?>
                            <button type="button" class="<?php echo $t === $termDefault ? 'is-active' : ''; ?>" data-fin-term="<?php echo $t; ?>" aria-pressed="<?php echo $t === $termDefault ? 'true' : 'false'; ?>"><?php echo $t; ?> mo</button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="finance-result">
                    <small>Estimated monthly payment</small>
                    <strong data-fin-monthly>–</strong>
                    <dl>
                        <dt>Amount financed</dt><dd data-fin-loan>–</dd>
                        <dt>Interest rate</dt><dd><?php echo rtrim(rtrim(number_format($apr, 2), '0'), '.'); ?>% a year</dd>
                        <dt>Total you'd pay</dt><dd data-fin-total>–</dd>
                    </dl>
                    <a class="btn btn-primary btn-block" href="pages/contact.php?car=<?php echo (int)$car['car_id']; ?>&amp;topic=finance"><?php echo store_icon('wallet', 16); ?> Ask about finance</a>
                </div>
            </div>
            <p class="muted small" style="margin:0.8rem 0 0;">Figures are an estimate to help you plan. Your actual rate depends on approval by our finance partner.</p>
        </section>
        <?php endif; ?>

        <section class="card car-specs">
            <div class="car-specs-head">
                <h2>Specifications</h2>
                <?php if (!empty($car['version_name'])): ?>
                    <span class="muted small">Version: <strong><?php echo store_e($car['version_name']); ?></strong></span>
                <?php endif; ?>
            </div>
            <div class="spec-groups">
                <?php foreach ($groupMeta as $g => [$label, $icon]): if (empty($specGroups[$g])) continue; ?>
                    <details class="spec-group"<?php echo in_array($g, ['overview', 'engine'], true) ? ' open' : ''; ?>>
                        <summary><?php echo store_icon($icon, 20); ?> <span><?php echo store_e($label); ?></span> <?php echo store_icon('chevron', 20); ?></summary>
                        <dl>
                            <?php foreach ($specGroups[$g] as [$k, $val]): ?>
                                <dt><?php echo store_e($k); ?></dt><dd><?php echo store_e($val); ?></dd>
                            <?php endforeach; ?>
                        </dl>
                    </details>
                <?php endforeach; ?>
            </div>
            <?php if (!empty($car['datasheet_url']) || ($modelHref && !empty($car['version_id']))): ?>
                <div class="car-specs-actions">
                    <?php if (!empty($car['datasheet_url'])): ?>
                        <a class="btn btn-primary" href="<?php echo store_e(store_img_src($car['datasheet_url'])); ?>" target="_blank" download>Product datasheet <?php echo store_icon('download', 18); ?></a>
                    <?php endif; ?>
                    <?php if ($modelHref): ?>
                        <a class="btn btn-secondary" href="<?php echo store_e($modelHref); ?>#versions">Compare <?php echo store_e($car['model']); ?> versions <?php echo store_icon('compare', 18); ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if (!empty($car['description'])): ?>
            <section class="card">
                <h2>About this car</h2>
                <p class="description"><?php echo store_e($car['description']); ?></p>
            </section>
        <?php endif; ?>
    </div>

    <aside class="buy-box">
        <div class="card buy-card">
            <div class="buy-status">
                <span class="badge badge-info"><?php echo store_e(store_label($car['condition'])); ?></span>
                <?php if ($isAvailable): ?><span class="badge badge-ok"><?php echo store_icon('check', 13); ?> Available</span><?php else: ?><span class="badge badge-danger">Sold</span><?php endif; ?>
            </div>
            <h1 class="buy-title"><?php echo store_e($title); ?></h1>
            <div class="buy-meta"><?php echo !empty($car['color']) ? store_e(ucfirst($car['color'])) . ' · ' : ''; ?><?php echo store_e(store_label($car['body_type'])); ?> · Listed <?php echo store_e(date('j M Y', strtotime($car['created_at']))); ?></div>

            <div class="buy-price"><?php echo store_price($car['price']); ?></div>
            <?php if ($monthly && $isAvailable): ?>
                <a class="buy-monthly" href="#finance"><span>or <strong><?php echo store_price($monthly); ?>/mo</strong> estimated</span> <?php echo store_icon('arrow', 14); ?> <small>Calculate</small></a>
            <?php endif; ?>

            <?php if ($reserveFlash): ?>
                <div class="alert alert-<?php echo $reserveFlash[0] === 'ok' ? 'success' : ($reserveFlash[0] === 'error' ? 'error' : 'info'); ?>" role="status"><?php echo store_e($reserveFlash[1]); ?></div>
            <?php endif; ?>
            <?php if ($isAvailable && $heldByMe): ?>
                <div class="hold-banner is-mine"><?php echo store_icon('lock', 18); ?><div><strong>Held for you</strong><small><?php echo store_e(store_time_left($hold['expires_at'])); ?> left · until <?php echo store_e(date('D j M, H:i', strtotime($hold['expires_at']))); ?></small></div></div>
            <?php elseif ($isAvailable && $heldByOther): ?>
                <div class="hold-banner"><?php echo store_icon('lock', 18); ?><div><strong>Reserved by another customer</strong><small>It may become available again in <?php echo store_e(store_time_left($hold['expires_at'])); ?>. Save it and check back.</small></div></div>
            <?php endif; ?>

            <?php if (count($siblings) > 1): ?>
                <div class="version-switch">
                    <span class="version-switch-label">Choose a version</span>
                    <?php foreach ($siblings as $s): $on = (int)$s['car_id'] === $carId; ?>
                        <a class="version-chip<?php echo $on ? ' is-active' : ''; ?>" href="car-details.php?id=<?php echo (int)$s['car_id']; ?>"<?php echo $on ? ' aria-current="page"' : ''; ?>>
                            <span><?php echo store_e($s['trim_level'] ?: $car['model']); ?></span>
                            <strong><?php echo store_price($s['price']); ?></strong>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="buy-actions">
                <?php if (!$isAvailable): ?>
                    <button class="btn btn-secondary btn-lg btn-block" disabled>This car has been sold</button>
                    <a class="btn btn-primary btn-lg btn-block" href="<?php echo store_e($modelHref ?: 'cars.php'); ?>">See similar cars</a>
                <?php elseif ($heldByOther): ?>
                    <button class="btn btn-secondary btn-lg btn-block" disabled><?php echo store_icon('lock', 18); ?> Reserved right now</button>
                    <a class="btn btn-outline btn-lg btn-block" href="book-test-drive.php?car=<?php echo (int)$car['car_id']; ?>"><?php echo store_icon('calendar', 18); ?> Book a free test drive</a>
                <?php else: ?>
                    <?php if ($inCart): ?>
                        <a class="btn btn-primary btn-lg btn-block" href="cart/index.php"><?php echo store_icon('check', 18); ?> In your cart · Check out</a>
                    <?php elseif ($isLoggedIn): ?>
                        <?php echo store_cart_button((int)$car['car_id'], store_icon('cart', 18) . ' Buy this car', 'btn btn-primary btn-lg btn-block'); ?>
                    <?php else: ?>
                        <a class="btn btn-primary btn-lg btn-block" href="login.php"><?php echo store_icon('cart', 18); ?> Log in to buy</a>
                    <?php endif; ?>
                    <a class="btn btn-outline btn-lg btn-block" href="book-test-drive.php?car=<?php echo (int)$car['car_id']; ?>"><?php echo store_icon('calendar', 18); ?> Book a free test drive</a>
                    <?php if ($heldByMe): ?>
                        <form method="post" action="reserve.php" data-confirm="Cancel your hold on this car?">
                            <input type="hidden" name="car_id" value="<?php echo (int)$car['car_id']; ?>"><input type="hidden" name="action" value="cancel">
                            <button class="link-btn buy-reserve-cancel" type="submit">Cancel my hold</button>
                        </form>
                    <?php elseif ($isLoggedIn): ?>
                        <form method="post" action="reserve.php">
                            <input type="hidden" name="car_id" value="<?php echo (int)$car['car_id']; ?>">
                            <button class="btn btn-ghost-dark btn-block buy-reserve" type="submit"><?php echo store_icon('lock', 16); ?> Reserve free for <?php echo (int)store_setting('reserve_hours'); ?> hours</button>
                        </form>
                    <?php else: ?>
                        <a class="btn btn-ghost-dark btn-block buy-reserve" href="login.php"><?php echo store_icon('lock', 16); ?> Log in to reserve free for <?php echo (int)store_setting('reserve_hours'); ?> hours</a>
                        <p class="buy-note">New here? <a href="register.php">Create a free account</a> in a minute.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div class="icon-actions">
                <?php store_fav_button((int)$car['car_id'], 'action'); ?>
                <?php store_compare_button($car, $images[0] ?? null, 'icon-action cmp-toggle-btn'); ?>
                <a class="icon-action" href="showroom.php?car=<?php echo (int)$car['car_id']; ?>"><?php echo store_icon('car', 22); ?><span>View in 3D</span></a>
                <button type="button" class="icon-action" data-share data-share-title="<?php echo store_e($title); ?>"><?php echo store_icon('share', 22); ?><span data-share-label>Share</span></button>
            </div>

            <a class="trade-line" href="trade-in.php?car=<?php echo (int)$car['car_id']; ?>"><?php echo store_icon('compare', 18); ?><span><strong>Have a car to trade in?</strong><small>Get an offer and take it off the price</small></span><?php echo store_icon('arrow', 16); ?></a>
            <a class="trade-line" href="licensing.php?car=<?php echo (int)$car['car_id']; ?>"><?php echo store_icon('shield', 18); ?><span><strong>We'll register &amp; license it</strong><small>Registration, licence and ownership papers, done for you</small></span><?php echo store_icon('arrow', 16); ?></a>

            <ul class="perks">
                <li><?php echo store_icon('refresh', 16); ?> <a href="pages/returns.php"><?php echo $returnDays; ?>-day money-back guarantee</a></li>
                <li><?php echo store_icon('shield', 16); ?> Inspected by the <?php echo store_e(STORE_NAME); ?> team</li>
                <li><?php echo store_icon('lock', 16); ?> Pay online with Paystack<?php echo store_cash_enabled() ? ' or in cash at handover' : ''; ?></li>
                <li><?php echo store_icon('check', 16); ?> See the car in person before handover</li>
            </ul>
            <?php if ($isAdmin): ?>
                <a class="btn btn-secondary btn-block" style="margin-top:1rem;" href="admin/edit-car.php?id=<?php echo (int)$car['car_id']; ?>"><?php echo store_icon('gear', 16); ?> Edit in admin</a>
            <?php endif; ?>
        </div>

        <div class="buy-help">
            <span class="buy-help-icon"><?php echo store_icon('mail', 18); ?></span>
            <div>
                <strong>Questions about this car?</strong>
                <a href="pages/contact.php?car=<?php echo (int)$car['car_id']; ?>">Ask our team</a>
                <?php if ($isAvailable): ?> · <a href="test-drive-game.php?car=<?php echo (int)$car['car_id']; ?>">Try it in the virtual test drive</a><?php endif; ?>
            </div>
        </div>
    </aside>
</div>

<?php if ($isAvailable): ?>
<div class="mobile-buybar" aria-label="Buy this car">
    <div><small><?php echo $monthly ? 'or ' . strip_tags(store_price($monthly)) . '/mo est.' : store_e($car['model'] ?: $car['brand']); ?></small><strong><?php echo store_price($car['price']); ?></strong></div>
    <a class="btn btn-outline" href="book-test-drive.php?car=<?php echo (int)$car['car_id']; ?>">Test drive</a>
    <?php if ($heldByOther): ?><span class="btn btn-secondary" aria-disabled="true">Reserved</span><?php else: ?>
    <?php if ($isLoggedIn && !$inCart): echo store_cart_button((int)$car['car_id'], 'Buy'); else: ?><a class="btn btn-primary" href="<?php echo $inCart ? 'cart/index.php' : 'login.php'; ?>"><?php echo $inCart ? 'Check out' : 'Buy'; ?></a><?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!empty($similar)): ?>
    <div class="section-head">
        <?php $plural = ['sedan' => 'sedans', 'suv' => 'SUVs', 'truck' => 'pick-ups', 'hatchback' => 'hatchbacks', 'coupe' => 'coupes', 'van' => 'vans', 'wagon' => 'estates', 'convertible' => 'convertibles']; ?>
        <h2 class="section-title">Other <?php echo store_e($plural[$car['body_type']] ?? 'cars'); ?> you might like</h2>
        <a href="cars.php?body_type=<?php echo store_e($car['body_type']); ?>">See all <?php echo store_icon('arrow', 15); ?></a>
    </div>
    <div class="product-grid">
        <?php foreach ($similar as $s) store_car_card($s, $similarThumbs[(int)$s['car_id']] ?? null); ?>
    </div>
<?php endif; ?>

<script>
// Photo gallery: arrows, thumbnails, keyboard and swipe; click the photo for full screen.
(function () {
    var photos = <?php echo json_encode(array_map('store_img_src', $images), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); ?>;
    var main = document.getElementById('mainImage'), idx = 0, box = null;
    if (!main || !photos.length) return;
    var counter = document.querySelector('[data-gallery-index]');
    var thumbs = document.querySelectorAll('[data-thumb]');

    function show(i) {
        idx = (i + photos.length) % photos.length;
        main.src = photos[idx];
        if (counter) counter.textContent = idx + 1;
        thumbs.forEach(function (t, k) { t.classList.toggle('active', k === idx); });
        if (box) { box.querySelector('img').src = photos[idx]; box.querySelector('[data-lb-count]').textContent = (idx + 1) + ' / ' + photos.length; }
    }
    document.querySelectorAll('[data-gallery-step]').forEach(function (b) {
        b.addEventListener('click', function (e) { e.stopPropagation(); show(idx + parseInt(b.dataset.galleryStep, 10)); });
    });
    thumbs.forEach(function (t) { t.addEventListener('click', function () { show(parseInt(t.dataset.thumb, 10)); }); });

    // Swipe on phones
    function swipe(el) {
        var x0 = null;
        el.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; }, { passive: true });
        el.addEventListener('touchend', function (e) {
            if (x0 === null) return;
            var dx = e.changedTouches[0].clientX - x0; x0 = null;
            if (Math.abs(dx) > 40) show(idx + (dx < 0 ? 1 : -1));
        });
    }
    swipe(document.querySelector('[data-gallery]'));

    // Full screen viewer
    var lastFocus = null;
    function open() {
        lastFocus = document.activeElement;
        box = document.createElement('div');
        box.className = 'photo-viewer';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-label', 'Photos');
        box.innerHTML = '<button type="button" class="lb-close" aria-label="Close">×</button>'
            + '<img alt="">'
            + (photos.length > 1 ? '<button type="button" class="lb-nav lb-prev" aria-label="Previous photo">‹</button><button type="button" class="lb-nav lb-next" aria-label="Next photo">›</button>' : '')
            + '<span class="lb-count" data-lb-count></span>';
        document.body.appendChild(box);
        document.body.style.overflow = 'hidden';
        box.querySelector('.lb-close').addEventListener('click', close);
        box.addEventListener('click', function (e) { if (e.target === box) close(); });
        var p = box.querySelector('.lb-prev'), n = box.querySelector('.lb-next');
        if (p) p.addEventListener('click', function () { show(idx - 1); });
        if (n) n.addEventListener('click', function () { show(idx + 1); });
        swipe(box);
        show(idx);
        box.querySelector('.lb-close').focus();
    }
    function close() {
        if (!box) return;
        box.remove(); box = null;
        document.body.style.overflow = '';
        if (lastFocus) lastFocus.focus();
    }
    document.querySelectorAll('[data-gallery-open]').forEach(function (b) { b.addEventListener('click', open); });
    document.addEventListener('keydown', function (e) {
        if (box) {
            if (e.key === 'Escape') close();
            if (e.key === 'ArrowRight') show(idx + 1);
            if (e.key === 'ArrowLeft') show(idx - 1);
            if (e.key === 'Tab') { e.preventDefault(); box.querySelector('.lb-close').focus(); }
        }
    });
})();

// Payment calculator
(function () {
    var box = document.querySelector('[data-finance]');
    if (!box) return;
    var price = parseFloat(box.dataset.price), apr = parseFloat(box.dataset.apr);
    var dep = box.querySelector('[data-fin-dep]'), term = parseInt((box.querySelector('[data-fin-term].is-active') || box.querySelector('[data-fin-term]')).dataset.finTerm, 10);
    var money = function (v) { return '₵' + Math.round(v).toLocaleString('en-US'); };
    function calc() {
        var depPct = parseFloat(dep.value), loan = price * (1 - depPct / 100), r = apr / 100 / 12;
        var m = r > 0 ? loan * r / (1 - Math.pow(1 + r, -term)) : loan / term;
        box.querySelector('[data-fin-dep-out]').textContent = depPct + '% · ' + money(price * depPct / 100);
        box.querySelector('[data-fin-monthly]').textContent = money(m) + '/mo';
        box.querySelector('[data-fin-loan]').textContent = money(loan);
        box.querySelector('[data-fin-total]').textContent = money(m * term + price * depPct / 100);
    }
    dep.addEventListener('input', calc);
    box.querySelectorAll('[data-fin-term]').forEach(function (b) {
        b.addEventListener('click', function () {
            term = parseInt(b.dataset.finTerm, 10);
            box.querySelectorAll('[data-fin-term]').forEach(function (x) { var on = x === b; x.classList.toggle('is-active', on); x.setAttribute('aria-pressed', on ? 'true' : 'false'); });
            calc();
        });
    });
    calc();
})();

// Share: the phone's share sheet if there is one, otherwise copy the link
document.querySelectorAll('[data-share]').forEach(function (b) {
    b.addEventListener('click', function () {
        var data = { title: b.dataset.shareTitle, url: location.href };
        var label = b.querySelector('[data-share-label]');
        if (navigator.share) { navigator.share(data).catch(function () {}); return; }
        if (navigator.clipboard) navigator.clipboard.writeText(location.href).then(function () {
            label.textContent = 'Link copied';
            setTimeout(function () { label.textContent = 'Share'; }, 2000);
        });
    });
});
</script>
<?php store_recent_block($carId); ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (window.CarJointRecent) CarJointRecent.save(<?php echo json_encode([
        'id'    => $carId,
        'title' => store_car_title($car),
        'price' => store_price($car['price']),
        'img'   => !empty($images[0]) ? store_img_src($images[0]) : '',
        'href'  => store_url('car-details.php?id=' . $carId),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>);
});
</script>

<?php endif; ?>

<?php store_footer(); ?>
