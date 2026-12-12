<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/includes/store.php';

$db = store_db();

// Latest approved, available cars
$latest = [];
$totalAvailable = 0;
try {
    $latest = $db->query("
        SELECT " . STORE_CAR_COLUMNS . "
        FROM cars c
        WHERE " . STORE_CAR_FOR_SALE . "
          AND c.car_id IN (SELECT MIN(c2.car_id) FROM cars c2
                           WHERE c2.status = 'available' AND c2.approval_status = 'approved'
                           GROUP BY COALESCE(c2.model_id, -c2.car_id))   -- one car per model, so the row isn't five Hiluxes
        ORDER BY c.created_at DESC, RAND()
        LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);
    $totalAvailable = (int)$db->query("SELECT COUNT(*) FROM cars c WHERE " . STORE_CAR_FOR_SALE)->fetchColumn();
} catch (Exception $e) {
    // Page still renders with empty sections
}

// Shop by budget: price bands with how many cars are in each
$budgets = [
    ['Under ₵500k',    0,       500000],
    ['₵500k – ₵1M',    500000,  1000000],
    ['₵1M – ₵2M',      1000000, 2000000],
    ['Over ₵2M',       2000000, null],
];
try {
    $stmt = $db->prepare("SELECT COUNT(*) FROM cars c WHERE " . STORE_CAR_FOR_SALE . " AND c.price >= :lo AND (:hi IS NULL OR c.price < :hi2)");
    foreach ($budgets as &$band) {
        $stmt->execute([':lo' => $band[1], ':hi' => $band[2], ':hi2' => $band[2]]);
        $band[] = (int)$stmt->fetchColumn();
    }
    unset($band);
} catch (Exception $e) {
    $budgets = [];
}

$thumbs = store_car_thumbs($db, array_column($latest, 'car_id'));

// Shop by type: the main body types, each with a photo of its best-stocked model
$typeTiles = [];
$popular = [];
try {
    $modelPhotos = store_model_photos($db);
    $rows = $db->query("
        SELECT m.model_id, m.name, m.slug, m.tagline, m.body_type, b.name AS brand, b.slug AS brand_slug,
               COUNT(c.car_id) AS n, MIN(c.price) AS from_price
        FROM car_models m
        JOIN car_brands b ON b.brand_id = m.brand_id
        JOIN cars c ON c.model_id = m.model_id AND " . STORE_CAR_FOR_SALE . "
        GROUP BY m.model_id
        ORDER BY n DESC, from_price ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $r['photo'] = $modelPhotos[(int)$r['model_id']] ?? null;
        if ($r['photo']) $popular[] = $r;
    }
    $bodyCounts = store_body_counts();
    $typeBlurb = ['suv' => 'Space and presence for family and rough roads', 'sedan' => 'Comfortable, efficient everyday saloons', 'truck' => 'Tough double-cab pick-ups for work and play'];
    foreach ($bodyCounts as $bt => $n) {
        foreach ($popular as $r) {
            if ($r['body_type'] === $bt) { $typeTiles[] = ['type' => $bt, 'n' => $n, 'photo' => $r['photo'], 'blurb' => $typeBlurb[$bt] ?? '']; break; }
        }
    }
} catch (Exception $e) {}
$popular = array_slice($popular, 0, 12);

store_header('Quality cars for sale', 'home', ['full' => true]);
?>

<section class="hero hero-xl hero-apple">
    <video autoplay muted loop playsinline preload="metadata" poster="assets/images/login-bg.webp">
        <source src="assets/videos/hero.mp4" type="video/mp4">
    </video>
    <div class="hero-inner">
        <h1>Find your next car.</h1>
        <p>Inspected cars, sold direct. Pay monthly, trade in your old car, and take <?php echo (int)store_setting('return_days'); ?> days to change your mind.</p>
        <form class="hero-search" action="cars.php" method="get" role="search">
            <?php echo store_icon('search', 20); ?>
            <input type="search" name="q" placeholder="Search a brand or model" aria-label="Search cars">
            <button class="btn btn-primary" type="submit">Search</button>
        </form>
        <div class="hero-quick">
            <?php foreach ($typeTiles as $t): ?>
                <a class="hero-chip" href="cars.php?body_type=<?php echo urlencode($t['type']); ?>"><?php echo store_e(STORE_BODY_TYPES[$t['type']] ?? ucfirst($t['type'])); ?>s</a>
            <?php endforeach; ?>
            <?php foreach ($budgets as [$label, $lo, $hi, $count]): if (!$count || $lo) continue;
                $href = 'cars.php?' . http_build_query(array_filter(['min_price' => $lo ?: null, 'max_price' => $hi])); ?>
                <a class="hero-chip" href="<?php echo store_e($href); ?>"><?php echo store_e($label); ?></a>
            <?php endforeach; ?>
            <a class="hero-chip" href="car-finder.php"><?php echo store_icon('spark', 14); ?> Help me choose</a>
        </div>
    </div>
</section>

<div class="content-inner" id="shop">

<?php if ($typeTiles): ?>
<section class="home-section">
    <div class="section-head">
        <h2 class="section-title">Shop by type</h2>
        <a href="cars.php">All cars <?php echo store_icon('arrow', 15); ?></a>
    </div>
    <div class="type-tiles">
        <?php foreach ($typeTiles as $t): ?>
            <a class="type-tile" href="cars.php?body_type=<?php echo urlencode($t['type']); ?>">
                <img src="<?php echo store_e(store_img_src($t['photo'])); ?>" alt="" loading="lazy">
                <span class="type-tile-text">
                    <strong><?php echo store_e(STORE_BODY_TYPES[$t['type']] ?? ucfirst($t['type'])); ?>s</strong>
                    <small><?php echo store_e($t['blurb']); ?></small>
                    <span class="type-tile-go"><?php echo (int)$t['n']; ?> for sale <?php echo store_icon('arrow', 15); ?></span>
                </span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($popular): ?>
<section class="home-section">
    <div class="section-head">
        <h2 class="section-title">Popular models</h2>
        <div class="rail-arrows">
            <button type="button" class="rail-btn" data-rail-prev aria-label="Scroll back"><?php echo store_icon('arrow-left', 18); ?></button>
            <button type="button" class="rail-btn" data-rail-next aria-label="Scroll forward"><?php echo store_icon('arrow', 18); ?></button>
        </div>
    </div>
    <div class="model-rail" data-rail>
        <?php foreach ($popular as $m): ?>
            <a class="rail-card" href="cars.php?brand=<?php echo urlencode($m['brand_slug']); ?>&amp;model=<?php echo urlencode($m['slug']); ?>">
                <span class="rail-img"><img src="<?php echo store_e(store_img_src($m['photo'])); ?>" alt="" loading="lazy"></span>
                <span class="rail-text">
                    <small><?php echo store_e($m['brand']); ?></small>
                    <strong><?php echo store_e($m['name']); ?></strong>
                    <span>From <?php echo store_price($m['from_price']); ?> · <?php echo (int)$m['n']; ?> for sale</span>
                </span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php store_recent_block(); ?>

<section class="home-section">
    <div class="section-head">
        <h2 class="section-title">Latest arrivals</h2>
        <?php if ($totalAvailable > 0): ?>
            <a href="cars.php">View all <?php echo $totalAvailable; ?> <?php echo store_icon('arrow', 15); ?></a>
        <?php endif; ?>
    </div>
    <?php if (empty($latest)): ?>
        <?php store_empty('car', 'No cars for sale right now', "We're restocking. New cars will appear here as soon as they arrive.", 'pages/contact.php', 'Contact us'); ?>
    <?php else: ?>
        <div class="product-grid">
            <?php foreach ($latest as $car) store_car_card($car, $thumbs[(int)$car['car_id']] ?? null); ?>
        </div>
    <?php endif; ?>
</section>

<section class="finder-promo">
    <div>
        <span class="finder-badge"><?php echo store_icon('spark', 16); ?> Car finder</span>
        <h2>Not sure which car is right for you?</h2>
        <p>Answer 6 quick questions about your budget, family and driving, and we'll recommend the best cars from our showroom.</p>
        <a class="btn btn-primary btn-lg" href="car-finder.php"><?php echo store_icon('spark', 18); ?> Find my car</a>
    </div>
    <div class="finder-promo-steps" aria-hidden="true">
        <div><?php echo store_icon('wallet', 18); ?> Your budget</div>
        <div><?php echo store_icon('users', 18); ?> Who's riding</div>
        <div><?php echo store_icon('road', 18); ?> Where you drive</div>
        <div><?php echo store_icon('fuel', 18); ?> Fuel type</div>
        <div><?php echo store_icon('gear', 18); ?> Gearbox</div>
        <div><?php echo store_icon('shield', 18); ?> New or used</div>
    </div>
</section>

<section class="home-section">
    <div class="section-head">
        <h2 class="section-title">Why <?php echo store_e(STORE_NAME); ?></h2>
        <a href="pages/how-it-works.php">How it works <?php echo store_icon('arrow', 15); ?></a>
    </div>
    <div class="why-grid">
        <div class="why-card"><span class="why-icon"><?php echo store_icon('shield', 22); ?></span><h3>Inspected by us</h3><p>Every car is checked by our team before it's listed.</p></div>
        <div class="why-card"><span class="why-icon"><?php echo store_icon('lock', 22); ?></span><h3>Hold it free</h3><p>Reserve a car for <?php echo (int)store_setting('reserve_hours'); ?> hours while you decide.</p></div>
        <div class="why-card"><span class="why-icon"><?php echo store_icon('calendar', 22); ?></span><h3>Try before you buy</h3><p><a href="book-test-drive.php">Book a free test drive</a> at our showroom or at home.</p></div>
        <div class="why-card"><span class="why-icon"><?php echo store_icon('refresh', 22); ?></span><h3><?php echo (int)store_setting('return_days'); ?>-day money-back</h3><p>Not the one? <a href="pages/returns.php">Bring it back</a> for a refund.</p></div>
    </div>
</section>

</div>

<script>
// "Popular models" row: arrow buttons scroll it by about one screen
(function () {
    var rail = document.querySelector('[data-rail]');
    if (!rail) return;
    function go(dir) { rail.scrollBy({ left: dir * rail.clientWidth * 0.85, behavior: 'smooth' }); }
    document.querySelector('[data-rail-prev]').addEventListener('click', function () { go(-1); });
    document.querySelector('[data-rail-next]').addEventListener('click', function () { go(1); });
})();
</script>

<?php store_footer(); ?>
