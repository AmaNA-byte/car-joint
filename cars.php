<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
require_once __DIR__ . '/includes/store.php';

$db = store_db();

$transmissions = ['automatic' => 'Automatic', 'manual' => 'Manual', 'semi-automatic' => 'Semi-automatic'];
$fuelTypes     = ['petrol' => 'Petrol', 'diesel' => 'Diesel', 'electric' => 'Electric', 'hybrid' => 'Hybrid'];
$conditions    = ['new' => 'New', 'used' => 'Used', 'refurbished' => 'Refurbished'];
$sorts = [
    'newest'     => ['Newest first',        'c.created_at DESC'],
    'price_asc'  => ['Price: low to high',  'c.price ASC'],
    'price_desc' => ['Price: high to low',  'c.price DESC'],
    'year_desc'  => ['Year: newest',        'c.year DESC'],
    'mileage'    => ['Lowest mileage',      'c.mileage IS NULL, c.mileage ASC'],
];

// ----- filters from URL (only accept known values) -----
$q            = trim($_GET['q'] ?? '');
$minPrice     = $_GET['min_price'] ?? '';
$maxPrice     = $_GET['max_price'] ?? '';
$bodyType     = array_key_exists($_GET['body_type'] ?? '', STORE_BODY_TYPES) ? $_GET['body_type'] : '';
$condition    = array_key_exists($_GET['condition'] ?? '', $conditions) ? $_GET['condition'] : '';
$transmission = array_key_exists($_GET['transmission'] ?? '', $transmissions) ? $_GET['transmission'] : '';
$fuel         = array_key_exists($_GET['fuel'] ?? '', $fuelTypes) ? $_GET['fuel'] : '';
$sort         = array_key_exists($_GET['sort'] ?? '', $sorts) ? $_GET['sort'] : 'newest';
$colorFilter  = mb_substr(trim($_GET['color'] ?? ''), 0, 80);

// Brand → model (from the URL slugs, e.g. ?brand=toyota&model=corolla)
$brandTree = store_brand_tree();
$brand = null; $brandId = 0; $model = null; $modelId = 0;
foreach ($brandTree as $bid => $b) {
    if ($b['slug'] === ($_GET['brand'] ?? '')) { $brand = $b; $brandId = $bid; break; }
}
if ($brand) {
    foreach ($brand['models'] as $mid => $m) {
        if ($m['slug'] === ($_GET['model'] ?? '')) { $model = $m; $modelId = $mid; break; }
    }
}

$cars  = [];
$error = '';

try {
    $sql = "SELECT " . STORE_CAR_COLUMNS . "
            FROM cars c
            LEFT JOIN car_models m ON m.model_id = c.model_id
            WHERE " . STORE_CAR_FOR_SALE;
    $params = [];

    if ($modelId) {
        $sql .= " AND c.model_id = :mid";
        $params[':mid'] = $modelId;
    } elseif ($brandId) {
        $sql .= " AND m.brand_id = :bid";
        $params[':bid'] = $brandId;
    }
    if ($q !== '') {
        $sql .= " AND (CONCAT_WS(' ', c.brand, c.model, c.trim_level) LIKE :q1 OR CONCAT_WS(' ', c.year, c.brand, c.model, c.trim_level) LIKE :q2)";
        $params[':q1'] = $params[':q2'] = "%{$q}%";
    }
    if ($colorFilter !== '') {
        // "White" matches "Pearl White" and the other way round
        $sql .= " AND c.color <> '' AND (c.color LIKE :c1 OR :c2 LIKE CONCAT('%', c.color, '%'))";
        $params[':c1'] = "%{$colorFilter}%";
        $params[':c2'] = $colorFilter;
    }
    if ($minPrice !== '' && is_numeric($minPrice)) {
        $sql .= " AND c.price >= :minPrice";
        $params[':minPrice'] = (float)$minPrice;
    }
    if ($maxPrice !== '' && is_numeric($maxPrice)) {
        $sql .= " AND c.price <= :maxPrice";
        $params[':maxPrice'] = (float)$maxPrice;
    }
    if ($bodyType !== '') {
        $sql .= " AND c.body_type = :bodyType";
        $params[':bodyType'] = $bodyType;
    }
    if ($condition !== '') {
        $sql .= " AND c.`condition` = :cond";
        $params[':cond'] = $condition;
    }
    if ($transmission !== '') {
        $sql .= " AND c.transmission = :trans";
        $params[':trans'] = $transmission;
    }
    if ($fuel !== '') {
        $sql .= " AND c.fuel_type = :fuel";
        $params[':fuel'] = $fuel;
    }

    $sql .= " ORDER BY " . $sorts[$sort][1];

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $cars = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = "We couldn't load cars right now. Please try again.";
}

$thumbs = store_car_thumbs($db, array_column($cars, 'car_id'));

$hasFilters = $q !== '' || $colorFilter !== '' || $minPrice !== '' || $maxPrice !== '' || $bodyType !== ''
           || $condition !== '' || $transmission !== '' || $fuel !== '';

if ($model)      { $pageTitle = $brand['name'] . ' ' . $model['name']; $subtitle = 'Every ' . $pageTitle . ' we have for sale, all years and trims.'; }
elseif ($brand)  { $pageTitle = $brand['name']; $subtitle = 'Choose a model, or browse every ' . $brand['name'] . ' we have for sale.'; }
else             { $pageTitle = $bodyType !== '' ? STORE_BODY_TYPES[$bodyType] . ' cars' : 'All cars'; $subtitle = 'Pick a model to see its photos, versions and specs, or browse the cars we have for sale.'; }
if ($q !== '') $pageTitle = 'Results for "' . $q . '"';

// Model cards (photo + link to the model page): this brand's models, or every model,
// narrowed by the search box and body type so "Pilot" or "SUV" finds the model page too.
$gridModels = [];
if (!$model) {
    foreach ($brandTree as $b) {
        if ($brand && $b['slug'] !== $brand['slug']) continue;
        foreach ($b['models'] as $m) {
            if ($bodyType !== '' && $m['body_type'] !== $bodyType) continue;
            if ($q !== '' && stripos($b['name'] . ' ' . $m['name'], $q) === false && stripos($m['name'], $q) === false) continue;
            $gridModels[] = [$b, $m];
        }
    }
}
// Models with photos first (keeps brand order otherwise)
if (!$brand) usort($gridModels, fn($a, $b) => empty($a[1]['hero_image']) <=> empty($b[1]['hero_image']));
// The filter box and "0 cars found" only help when there are cars to filter
$showListings = $cars || $error || ($hasFilters && !$gridModels);

$activeKey = $model ? 'model:' . $brand['slug'] . '/' . $model['slug'] : ($brand ? 'brand:' . $brand['slug'] : 'cars');

// Builds a link to this page keeping current filters, with some values changed.
function cars_link(array $changes): string {
    $params = array_merge($_GET, $changes);
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return 'cars.php' . ($params ? '?' . http_build_query($params) : '');
}

function select_options(array $options, string $current, string $anyLabel): string {
    $html = '<option value="">' . store_e($anyLabel) . '</option>';
    foreach ($options as $value => $label) {
        $sel = $current === (string)$value ? ' selected' : '';
        $html .= '<option value="' . store_e($value) . '"' . $sel . '>' . store_e($label) . '</option>';
    }
    return $html;
}

store_header($pageTitle, $activeKey, $model ? ['full' => true] : []);
?>

<?php if ($model): ?>
    <?php require __DIR__ . '/includes/model_page.php'; ?>

    <section class="model-section model-forsale" id="for-sale">
        <h2 class="model-section-title"><?php echo store_e($brand['name'] . ' ' . $model['name']); ?> for sale</h2>
<?php else: ?>

<nav class="breadcrumbs" aria-label="Breadcrumb">
    <a href="index.php">Home</a><span aria-hidden="true">/</span>
    <?php if ($brand): ?>
        <a href="cars.php">Cars</a><span aria-hidden="true">/</span>
        <?php if ($model): ?>
            <a href="cars.php?brand=<?php echo store_e(urlencode($brand['slug'])); ?>"><?php echo store_e($brand['name']); ?></a><span aria-hidden="true">/</span>
            <span><?php echo store_e($model['name']); ?></span>
        <?php else: ?>
            <span><?php echo store_e($brand['name']); ?></span>
        <?php endif; ?>
    <?php else: ?>
        <span>Cars</span>
    <?php endif; ?>
</nav>

<div class="page-head">
    <div>
        <h1 class="page-title"><?php echo store_e($pageTitle); ?></h1>
        <p class="page-subtitle"><?php echo store_e($subtitle); ?></p>
    </div>
</div>

<?php endif; ?>

<?php if (!$brand && $q === '') store_recent_block(); ?>

<?php if (!$brand && !empty($brandTree) && $q === ''): ?>
    <!-- Brands -->
    <div class="pills" aria-label="Brands">
        <a class="pill active" href="cars.php">All brands</a>
        <?php foreach ($brandTree as $b): ?>
            <a class="pill" href="cars.php?brand=<?php echo store_e(urlencode($b['slug'])); ?>"><?php echo store_e($b['name']); ?><?php echo $b['count'] ? ' (' . $b['count'] . ')' : ''; ?></a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($gridModels): ?>
    <!-- Models -->
    <div class="section-head section-head-first">
        <h2 class="section-title"><?php echo $brand ? store_e($brand['name']) . ' models' : ($q !== '' ? 'Matching models' : 'Our models'); ?></h2>
        <a href="compare.php"><?php echo store_icon('compare', 15); ?> Compare models</a>
    </div>
    <div class="product-grid model-grid">
        <?php foreach ($gridModels as [$b, $m]) store_model_card($b, $m); ?>
    </div>
<?php endif; ?>

<?php if (!$showListings): ?>
    <?php if (!$model): ?>
        <div class="listing-note">
            <?php echo store_icon('car', 20); ?>
            <p><strong>No cars are listed for sale right now.</strong> Open a model above to see its photos, versions and specs, or <a href="pages/contact.php">tell us what you're looking for</a>.</p>
        </div>
    <?php else: ?>
        <?php store_empty('car', 'No ' . $pageTitle . ' for sale right now', 'New arrivals appear here as soon as they are in stock. Tell us what you are looking for and we will let you know.', 'pages/contact.php', 'Ask about a ' . $pageTitle); ?>
    <?php endif; ?>
<?php else: ?>

<?php if (!$model && $gridModels): ?>
    <div class="section-head"><h2 class="section-title">Cars for sale</h2></div>
<?php endif; ?>

<div class="shop-layout">
<details class="filter-panel" open data-filter-panel>
<summary><?php echo store_icon('grid', 16); ?> Filters<?php echo $hasFilters ? ' <span class="nav-badge">on</span>' : ''; ?></summary>
<form class="filters" method="get" action="cars.php">
    <?php if ($brand): ?><input type="hidden" name="brand" value="<?php echo store_e($brand['slug']); ?>"><?php endif; ?>
    <?php if ($model): ?><input type="hidden" name="model" value="<?php echo store_e($model['slug']); ?>"><?php endif; ?>
    <?php if ($colorFilter !== ''): ?><input type="hidden" name="color" value="<?php echo store_e($colorFilter); ?>"><?php endif; ?>
    <input type="hidden" name="sort" value="<?php echo store_e($sort); ?>">

    <div>
        <label for="f-q">Search</label>
        <input id="f-q" type="search" name="q" value="<?php echo store_e($q); ?>" placeholder="e.g. Corolla LE, 2022 Camry">
    </div>
    <div>
        <label for="f-body">Body type</label>
        <select id="f-body" name="body_type"><?php echo select_options(STORE_BODY_TYPES, $bodyType, 'Any'); ?></select>
    </div>
    <div>
        <label for="f-cond">Condition</label>
        <select id="f-cond" name="condition"><?php echo select_options($conditions, $condition, 'Any'); ?></select>
    </div>
    <div>
        <label for="f-trans">Transmission</label>
        <select id="f-trans" name="transmission"><?php echo select_options($transmissions, $transmission, 'Any'); ?></select>
    </div>
    <div>
        <label for="f-fuel">Fuel</label>
        <select id="f-fuel" name="fuel"><?php echo select_options($fuelTypes, $fuel, 'Any'); ?></select>
    </div>
    <div>
        <label for="f-min">Price (₵)</label>
        <div class="field-price">
            <input id="f-min" type="number" name="min_price" value="<?php echo store_e($minPrice); ?>" placeholder="Min" min="0" step="any">
            <input type="number" name="max_price" value="<?php echo store_e($maxPrice); ?>" placeholder="Max" min="0" step="any" aria-label="Maximum price">
        </div>
    </div>
    <div class="filters-actions">
        <?php if ($hasFilters): ?>
            <a class="btn btn-secondary" href="<?php echo store_e($brand ? 'cars.php?brand=' . urlencode($brand['slug']) . ($model ? '&model=' . urlencode($model['slug']) : '') : 'cars.php'); ?>">Clear filters</a>
        <?php endif; ?>
        <button class="btn btn-primary" type="submit"><?php echo store_icon('search', 16); ?> Apply filters</button>
    </div>
</form>
</details>
<div class="shop-results">

<?php if ($error): ?>
    <div class="alert alert-error"><?php echo store_e($error); ?></div>
<?php else: ?>
    <div class="results-bar" id="results">
        <div class="results-count">
            <strong><?php echo count($cars); ?></strong> <?php echo count($cars) === 1 ? 'car' : 'cars'; ?> found
            <?php if ($colorFilter !== ''): ?>
                <a class="filter-chip" href="<?php echo store_e(cars_link(['color' => ''])); ?>#results" title="Remove colour filter">Colour: <?php echo store_e($colorFilter); ?> <?php echo store_icon('close', 12); ?></a>
            <?php endif; ?>
        </div>
        <form class="sort" method="get" action="cars.php">
            <?php foreach ($_GET as $k => $v): if ($k === 'sort' || is_array($v)) continue; ?>
                <input type="hidden" name="<?php echo store_e($k); ?>" value="<?php echo store_e($v); ?>">
            <?php endforeach; ?>
            <label for="sort" style="margin:0;">Sort by</label>
            <select id="sort" name="sort" data-autosubmit>
                <?php foreach ($sorts as $key => [$label]): ?>
                    <option value="<?php echo store_e($key); ?>"<?php echo $sort === $key ? ' selected' : ''; ?>><?php echo store_e($label); ?></option>
                <?php endforeach; ?>
            </select>
            <noscript><button class="btn btn-secondary btn-sm">Go</button></noscript>
        </form>
    </div>

    <?php if (empty($cars)): ?>
        <?php if ($hasFilters): ?>
            <?php store_empty('search', 'No cars match your filters', 'Try removing a filter or searching for a different brand or model.', 'cars.php', 'Clear filters'); ?>
        <?php elseif ($brand): ?>
            <?php store_empty('car', 'No ' . $pageTitle . ' for sale right now', 'New arrivals appear here as soon as they are in stock. Tell us what you are looking for and we will let you know.', 'pages/contact.php', 'Ask about a ' . $pageTitle); ?>
        <?php else: ?>
            <?php store_empty('car', 'No cars for sale right now', "We're restocking. New cars will appear here as soon as they arrive."); ?>
        <?php endif; ?>
    <?php else: ?>
        <div class="product-grid">
            <?php foreach ($cars as $car) store_car_card($car, $thumbs[(int)$car['car_id']] ?? null); ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
</div><!-- /.shop-results -->
</div><!-- /.shop-layout -->
<script>
// Filters start folded away on small screens (tap "Filters" to open)
if (window.matchMedia('(max-width: 900px)').matches) document.querySelectorAll('[data-filter-panel]').forEach(function (d) { d.open = false; });
</script>
<?php endif; /* showListings */ ?>

<?php if ($model): ?>
    </section>

    <?php if (count($brand['models']) > 1): ?>
        <section class="model-section">
            <h2 class="model-section-sub">More <?php echo store_e($brand['name']); ?> models</h2>
            <div class="product-grid model-grid">
                <?php foreach ($brand['models'] as $m): if ($m['slug'] !== $model['slug']) store_model_card($brand, $m); endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div><!-- /.content-inner -->
<?php endif; ?>

<?php store_footer(); ?>
