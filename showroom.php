<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// 3D virtual showroom: spin the car, look inside, choose paint, rims, upholstery and trim, and see the price update.
// showroom.php?car=12   → a specific car for sale (price = the car's price)
// showroom.php?model=4  → a showroom model (price = the model's lowest version price, if set)
// showroom.php          → choose a car
require_once __DIR__ . '/includes/showroom.php';

$db = store_db();
$isLoggedIn = store_is_logged_in();

$carId   = (int)($_GET['car'] ?? 0);
$modelId = (int)($_GET['model'] ?? 0);
$subject = null;   // what is on display

try {
    if ($carId > 0) {
        $stmt = $db->prepare("
            SELECT c.car_id, c.model_id, c.brand, c.model, c.trim_level, c.year, c.price, c.body_type, c.color, c.status,
                   c.`condition`, c.transmission, c.fuel_type, c.engine_size, c.mileage,
                   b.slug AS brand_slug, m.slug AS model_slug, v.name AS version_name
            FROM cars c
            LEFT JOIN car_models m ON m.model_id = c.model_id
            LEFT JOIN car_brands b ON b.brand_id = m.brand_id
            LEFT JOIN model_versions v ON v.version_id = c.version_id AND v.model_id = c.model_id
            WHERE c.car_id = :id AND c.approval_status = 'approved' AND c.status IN ('available', 'sold')
        ");
        $stmt->execute([':id' => $carId]);
        if ($car = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $subject = [
                'type' => 'car', 'car_id' => (int)$car['car_id'], 'model_id' => (int)$car['model_id'],
                'title' => store_car_title($car), 'body' => $car['body_type'], 'color' => $car['color'],
                'price' => (float)$car['price'], 'available' => $car['status'] === 'available',
                'facts' => array_filter([
                    $car['version_name'] ?? null, store_label($car['condition']), store_label($car['transmission']),
                    store_label($car['fuel_type']), $car['engine_size'] ?: null,
                    $car['mileage'] !== null ? number_format((int)$car['mileage']) . ' km' : null,
                ]),
                'page' => 'car-details.php?id=' . (int)$car['car_id'],
                'book' => 'book-test-drive.php?car=' . (int)$car['car_id'],
            ];
        }
    } elseif ($modelId > 0) {
        $stmt = $db->prepare("
            SELECT m.model_id, m.name, m.slug, m.body_type, b.name AS brand, b.slug AS brand_slug,
                   (SELECT MIN(price_from) FROM model_versions mv WHERE mv.model_id = m.model_id AND mv.price_from > 0) AS price_from,
                   (SELECT COUNT(*) FROM cars c WHERE c.model_id = m.model_id AND c.status = 'available' AND c.approval_status = 'approved') AS for_sale
            FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
            WHERE m.model_id = :id
        ");
        $stmt->execute([':id' => $modelId]);
        if ($m = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $subject = [
                'type' => 'model', 'car_id' => null, 'model_id' => (int)$m['model_id'],
                'title' => $m['brand'] . ' ' . $m['name'], 'body' => $m['body_type'] ?: 'sedan', 'color' => null,
                'price' => $m['price_from'] !== null ? (float)$m['price_from'] : null, 'available' => false,
                'facts' => array_filter([store_label($m['body_type'] ?: ''), (int)$m['for_sale'] ? (int)$m['for_sale'] . ' for sale now' : 'Not in stock right now']),
                'page' => 'cars.php?brand=' . urlencode($m['brand_slug']) . '&model=' . urlencode($m['slug']),
                'book' => 'book-test-drive.php',
            ];
        }
    }
} catch (Exception $e) {
    $subject = null;
}

// Cars and models to choose from (picker under the viewer, or the whole page when nothing is chosen)
$choices = [];
try {
    // One card per catalogue model, with its photo, starting price and how many are for sale
    $models = $db->query("
        SELECT m.model_id, m.name, m.body_type, m.hero_image, b.name AS brand,
               (SELECT hex FROM model_colors mc WHERE mc.model_id = m.model_id ORDER BY sort_order, color_id LIMIT 1) AS hex,
               (SELECT MIN(c.price) FROM cars c WHERE c.model_id = m.model_id AND " . STORE_CAR_FOR_SALE . ") AS from_price,
               (SELECT COUNT(*) FROM cars c WHERE c.model_id = m.model_id AND " . STORE_CAR_FOR_SALE . ") AS for_sale
        FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
        WHERE EXISTS (SELECT 1 FROM model_colors mc WHERE mc.model_id = m.model_id)
           OR EXISTS (SELECT 1 FROM model_versions mv WHERE mv.model_id = m.model_id)
        ORDER BY b.sort_order, b.name, m.sort_order, m.name
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($models as $m) {
        $sub = $m['for_sale'] > 0 ? 'From ' . store_price($m['from_price']) . ' · ' . (int)$m['for_sale'] . ' for sale' : 'See it in 3D';
        $choices[] = ['href' => 'showroom.php?model=' . (int)$m['model_id'], 'title' => $m['brand'] . ' ' . $m['name'], 'sub' => $sub,
                      'img' => store_model_photos($db)[(int)$m['model_id']] ?? ($m['hero_image'] ?: null), 'body' => $m['body_type'], 'hex' => $m['hex'] ?: '#C9CDD2',
                      'active' => $subject && $subject['model_id'] === (int)$m['model_id']];
    }
    // Cars for sale that aren't part of the catalogue still get their own card
    $cars = $db->query("SELECT " . STORE_CAR_COLUMNS . " FROM cars c WHERE " . STORE_CAR_FOR_SALE . " AND c.model_id IS NULL ORDER BY c.created_at DESC LIMIT 24")->fetchAll(PDO::FETCH_ASSOC);
    $thumbs = store_car_thumbs($db, array_column($cars, 'car_id'));
    foreach ($cars as $c) {
        $choices[] = ['href' => 'showroom.php?car=' . (int)$c['car_id'], 'title' => store_car_title($c), 'sub' => store_price($c['price']),
                      'img' => $thumbs[(int)$c['car_id']] ?? null, 'body' => $c['body_type'], 'hex' => '#C9CDD2', 'active' => $subject && $subject['car_id'] === (int)$c['car_id']];
    }
} catch (Exception $e) {}

store_header($subject ? $subject['title'] . ' in 3D' : '3D showroom', 'showroom', [
    'head' => '<link rel="stylesheet" href="' . store_e(store_url('assets/css/showroom.css')) . '?v=2">'
            . '<script src="' . store_e(store_url('assets/js/model-viewer-setup.js')) . '?v=1"></script><script type="module" src="https://cdn.jsdelivr.net/npm/@google/model-viewer@3.5.0/dist/model-viewer.min.js"></script>',
]);
?>

<nav class="breadcrumbs" aria-label="Breadcrumb">
    <a href="index.php">Home</a><span aria-hidden="true">/</span>
    <?php if ($subject): ?>
        <a href="showroom.php">3D showroom</a><span aria-hidden="true">/</span><span><?php echo store_e($subject['title']); ?></span>
    <?php else: ?>
        <span>3D showroom</span>
    <?php endif; ?>
</nav>

<?php if (!$subject): ?>
    <section class="sr-intro">
        <span class="finder-badge"><?php echo store_icon('car', 16); ?> 3D</span>
        <h1>Virtual showroom</h1>
        <p>Pick a car to see it in 3D. Spin it around, look inside, and try different paint, rims, seats and trim, with the price updating as you go.</p>
    </section>
    <?php if (($carId || $modelId)): ?>
        <div class="alert alert-error">That car isn't in the showroom any more. Choose another one below.</div>
    <?php endif; ?>
<?php else:
    $settings = showroom_model_settings($db, $subject['model_id']);
    $options  = showroom_options($db);
    // Uploaded 3D models only offer the options they can actually show (a part must be linked
    // to one of the model's materials in Admin → 3D showroom). Built-in shapes have every part.
    if (!empty($settings['glb_url'])) {
        $linked = array_values(showroom_material_map($settings));
        foreach (['rims' => 'Rims', 'seats' => 'Seats', 'trim' => 'Trim'] as $g => $part) {
            if (!in_array($part, $linked, true)) $options[$g] = [];
        }
    }
    $config = [
        'src'      => showroom_model_src($subject['body'], $settings),
        'custom'   => !empty($settings['glb_url']),
        'materialMap' => (object)showroom_material_map($settings),
        'shape'    => showroom_shape($subject['body'], $settings),
        'base'     => $subject['price'],
        'paints'   => showroom_paints($db, $subject['model_id'], $subject['color']),
        'options'  => $options,
        'title'    => $subject['title'],
        'contact'  => 'pages/contact.php',
    ];
?>

<div class="sr-layout">
    <section class="sr-stage-wrap">
        <div class="sr-stage" data-sr-stage>
            <model-viewer data-sr-viewer
                src="<?php echo store_e($config['src']); ?>"
                alt="3D model of the <?php echo store_e($subject['title']); ?>"
                camera-controls touch-action="pan-y" auto-rotate auto-rotate-delay="2500" rotation-per-second="18deg"
                interaction-prompt="auto" shadow-intensity="1.1" shadow-softness="0.8" exposure="1.05"
                environment-image="neutral" camera-orbit="35deg 75deg 88%" min-camera-orbit="auto 10deg auto"
                max-camera-orbit="auto 92deg auto" field-of-view="30deg" interpolation-decay="120">
                <div slot="progress-bar" class="sr-progress"><span data-sr-progress></span></div>
            </model-viewer>
            <div class="sr-loading" data-sr-loading><?php echo store_icon('car', 40); ?><span>Loading 3D car…</span></div>
            <div class="sr-error" data-sr-error hidden><?php echo store_icon('info', 28); ?><span>The 3D view couldn't load. Check your internet connection and refresh the page.</span></div>

            <div class="sr-views" role="group" aria-label="View">
                <button type="button" class="is-active" data-sr-view="exterior"><?php echo store_icon('car', 16); ?> Exterior</button>
                <button type="button" data-sr-view="interior"><?php echo store_icon('user', 16); ?> Interior</button>
            </div>
            <div class="sr-tools">
                <button type="button" class="icon-btn" data-sr-spin aria-pressed="true" title="Turn auto-rotate on or off"><?php echo store_icon('refresh', 18); ?></button>
                <button type="button" class="icon-btn" data-sr-reset title="Reset the view"><?php echo store_icon('back', 18); ?></button>
            </div>
            <p class="sr-hint">Drag to rotate · scroll or pinch to zoom</p>
        </div>
        <p class="muted small sr-note">
            <?php if ($config['custom']): ?>
                3D model of the <?php echo store_e($subject['title']); ?>.
                <?php echo showroom_credit_html($settings); ?>
            <?php else: ?>
                The 3D model shows a typical <?php echo store_e(strtolower(SHOWROOM_SHAPES[$config['shape']][0])); ?> shape with your chosen colours and options. See the <a href="<?php echo store_e($subject['page']); ?>">photos and full specifications</a> for this exact car.
            <?php endif; ?>
        </p>
    </section>

    <aside class="sr-panel card">
        <p class="sr-kicker">Build your <?php echo store_e($subject['type'] === 'car' ? 'car' : 'model'); ?></p>
        <h1 class="sr-title"><?php echo store_e($subject['title']); ?></h1>
        <?php if ($subject['facts']): ?><p class="muted small sr-facts"><?php echo store_e(implode(' · ', $subject['facts'])); ?></p><?php endif; ?>

        <div class="sr-group">
            <div class="sr-group-head"><h2>Paint</h2><span class="sr-choice" data-sr-name="paint"></span></div>
            <div class="swatches swatches-sm sr-swatches" role="radiogroup" aria-label="Paint colour" data-sr-paints></div>
        </div>

        <?php foreach (SHOWROOM_GROUPS as $g => [$label, $hint]): if (empty($options[$g])) continue; ?>
            <div class="sr-group">
                <div class="sr-group-head"><h2><?php echo store_e($label); ?></h2><span class="sr-choice" data-sr-name="<?php echo $g; ?>"></span></div>
                <div class="sr-options" role="radiogroup" aria-label="<?php echo store_e($hint); ?>" data-sr-group="<?php echo $g; ?>">
                    <?php foreach ($options[$g] as $i => $o): ?>
                        <button type="button" role="radio" class="sr-option<?php echo $i === 0 ? ' is-active' : ''; ?>" aria-checked="<?php echo $i === 0 ? 'true' : 'false'; ?>" data-sr-option="<?php echo $i; ?>">
                            <span class="sr-option-dot sr-finish-<?php echo store_e($o['finish']); ?>" style="--c:<?php echo store_e($o['hex']); ?>"></span>
                            <span class="sr-option-name"><?php echo store_e($o['name']); ?></span>
                            <span class="sr-option-price"><?php echo $o['price'] > 0 ? '+' . store_price($o['price']) : 'Included'; ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="sr-summary">
            <dl data-sr-lines>
                <dt><?php echo store_e($subject['type'] === 'car' ? 'Car price' : 'Starting price'); ?></dt>
                <dd><?php echo $subject['price'] !== null ? store_price($subject['price']) : 'On request'; ?></dd>
            </dl>
            <div class="sr-total">
                <span><?php echo $subject['price'] !== null ? 'Estimated total' : 'Options total'; ?></span>
                <strong data-sr-total><?php echo $subject['price'] !== null ? store_price($subject['price']) : store_price(0); ?></strong>
            </div>
            <p class="muted small" style="margin:0.4rem 0 0;">Paint colours are subject to stock. Extra options are fitted by <?php echo store_e(STORE_NAME); ?> and confirmed with you before handover.</p>
        </div>

        <div class="sr-actions">
            <?php if ($subject['type'] === 'car' && $subject['available']): ?>
                <?php if ($isLoggedIn): ?>
                    <?php echo store_cart_button((int)$subject['car_id'], store_icon('cart', 18) . ' Add car to cart', 'btn btn-primary btn-lg btn-block'); ?>
                <?php else: ?>
                    <a class="btn btn-primary btn-lg btn-block" href="login.php"><?php echo store_icon('login', 18); ?> Log in to buy</a>
                <?php endif; ?>
            <?php elseif ($subject['type'] === 'car'): ?>
                <button class="btn btn-secondary btn-lg btn-block" disabled>This car has been sold</button>
            <?php endif; ?>
            <a class="btn btn-secondary btn-block" href="#" data-sr-ask><?php echo store_icon('mail', 16); ?> Ask about this build</a>
            <a class="btn btn-secondary btn-block" href="<?php echo store_e($subject['book']); ?>"><?php echo store_icon('calendar', 16); ?> Book a test drive</a>
            <a class="btn btn-ghost-dark btn-block" href="<?php echo store_e($subject['page']); ?>"><?php echo store_icon('arrow', 16); ?> <?php echo $subject['type'] === 'car' ? 'Photos and full specifications' : 'Model page and cars for sale'; ?></a>
        </div>
    </aside>
</div>

<script>window.SHOWROOM = <?php echo json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;</script>
<script src="assets/js/showroom.js?v=7"></script>
<?php endif; ?>

<?php if ($choices): ?>
    <h2 class="section-title" style="margin:2rem 0 0.9rem;"><?php echo $subject ? 'See another car in 3D' : 'Choose a car'; ?></h2>
    <div class="sr-choices">
        <?php foreach ($choices as $c): ?>
            <a class="sr-choice-card<?php echo $c['active'] ? ' is-active' : ''; ?>" href="<?php echo store_e($c['href']); ?>">
                <span class="sr-choice-img">
                    <?php if ($c['img']): ?><img src="<?php echo store_e(store_img_src($c['img'])); ?>" alt="" loading="lazy">
                    <?php else: ?><?php echo store_car_svg($c['hex'], null, in_array($c['body'], ['suv', 'truck', 'van', 'wagon'], true)); ?><?php endif; ?>
                </span>
                <span class="sr-choice-text"><strong><?php echo store_e($c['title']); ?></strong><small><?php echo store_e($c['sub']); ?></small></span>
                <span class="sr-choice-go"><?php echo store_icon('arrow', 16); ?></span>
            </a>
        <?php endforeach; ?>
    </div>
<?php elseif (!$subject): ?>
    <?php store_empty('car', 'No cars in the showroom yet', 'Cars appear here as soon as they are added in the admin panel.', 'cars.php', 'Browse cars'); ?>
<?php endif; ?>

<?php store_footer(); ?>
