<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Add a car, the simple way: pick the model, pick the version, then only what is unique to this car
// (year, price, condition, mileage, colour, photos). Specifications, body type, engine, fuel, gearbox,
// doors and photos come from the catalogue. Models that aren't in the catalogue yet are requested
// from the website maker (admin/request-model.php), who adds the specs, photos and 3D model.
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

// ---------- Catalogue data for the picker ----------
$tree = store_brand_tree();
$versions = [];   // model_id => [version rows]
foreach ($db->query("SELECT v.version_id, v.model_id, v.name, v.price_from, v.specs,
                            (SELECT c.price FROM cars c WHERE c.version_id = v.version_id ORDER BY c.created_at DESC LIMIT 1) AS last_price
                     FROM model_versions v ORDER BY v.model_id, v.sort_order, v.version_id") as $v) {
    $versions[(int)$v['model_id']][] = $v;
}
$colours = [];    // model_id => [colour rows]
foreach ($db->query("SELECT color_id, model_id, name, hex, hex2, image_url FROM model_colors ORDER BY model_id, sort_order, color_id") as $c) {
    $colours[(int)$c['model_id']][] = $c;
}

// ---------- Helpers ----------
/** Photo paths to reuse: other cars of this version first, then of this model. Shared catalogue photos are reused;
 *  photos uploaded for one particular car are copied, so deleting them later never affects the new car. */
function addcar_photos(PDO $db, int $modelId, int $versionId): array {
    $stmt = $db->prepare("SELECT i.image_path FROM images i JOIN cars c ON c.car_id = i.item_id AND i.item_type = 'car'
                          WHERE c.model_id = :m ORDER BY (c.version_id = :v) DESC, c.created_at DESC, i.is_primary DESC, i.display_order, i.image_id");
    $stmt->execute([':m' => $modelId, ':v' => $versionId]);
    $paths = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $p) {
        if (!in_array($p, $paths, true)) $paths[] = $p;
        if (count($paths) >= 6) break;
    }
    return $paths;
}

$errors = [];
$form = ['model_id' => (int)($_GET['model'] ?? 0), 'version_id' => 0, 'year' => (int)date('Y'), 'price' => '', 'condition' => 'new',
         'mileage' => '', 'color' => '', 'status' => 'available', 'description' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (['model_id', 'version_id', 'year'] as $k) $form[$k] = (int)($_POST[$k] ?? 0);
    foreach (['price', 'condition', 'mileage', 'color', 'status', 'description'] as $k) $form[$k] = trim((string)($_POST[$k] ?? ''));

    $model = null;
    foreach ($tree as $b) if (isset($b['models'][$form['model_id']])) $model = $b['models'][$form['model_id']] + ['brand' => $b['name']];
    $version = null;
    foreach ($versions[$form['model_id']] ?? [] as $v) if ((int)$v['version_id'] === $form['version_id']) $version = $v;

    if (!$model) $errors[] = 'Choose the car model.';
    elseif (!$version) $errors[] = 'Choose the version.';
    if ($form['year'] < 1990 || $form['year'] > (int)date('Y') + 1) $errors[] = 'Enter a valid year.';
    $price = (float)preg_replace('/[^\d.]/', '', $form['price']);
    if ($price <= 0) $errors[] = 'Enter the price.';
    if (!isset(ADMIN_CONDITIONS[$form['condition']])) $form['condition'] = 'used';
    $mileage = $form['condition'] === 'new' ? 0 : (int)preg_replace('/\D/', '', $form['mileage']);
    if ($form['condition'] !== 'new' && $form['mileage'] === '') $errors[] = 'Enter the mileage for a used car.';
    if ($form['color'] === '') $errors[] = 'Choose the colour.';
    if (!isset(ADMIN_STATUSES[$form['status']])) $form['status'] = 'available';
    if (mb_strlen($form['description']) > 4000) $errors[] = 'Keep the notes under 4,000 characters.';

    $uploaded = !empty($_FILES['photos']['name'][0]);
    $reuse = [];
    if (!$errors) {
        $reuse = $uploaded ? [] : addcar_photos($db, $form['model_id'], $form['version_id']);
        if (!$uploaded && !$reuse) $errors[] = 'There are no photos of this model yet. Please add at least one photo.';
    }

    if (!$errors) {
        $d = admin_version_details($db, $model, $version);
        try {
            $db->beginTransaction();
            $db->prepare("INSERT INTO cars (seller_id, model_id, version_id, brand, model, trim_level, year, price, mileage, `condition`, body_type, doors,
                                            transmission, fuel_type, color, engine_size, description, status, approval_status, approved_by, approval_date, created_at)
                          VALUES (:seller, :model_id, :version_id, :brand, :model, :trim, :year, :price, :mileage, :cond, :body, :doors,
                                  :trans, :fuel, :color, :engine, :descr, :status, 'approved', :admin, NOW(), NOW())")
               ->execute([
                   ':seller' => (int)$db->query("SELECT MIN(user_id) FROM users WHERE role = 'admin'")->fetchColumn() ?: (int)$_SESSION['user_id'],
                   ':admin' => (int)$_SESSION['user_id'], ':model_id' => $form['model_id'], ':version_id' => $form['version_id'],
                   ':brand' => $model['brand'], ':model' => $model['name'], ':trim' => $d['trim_level'] ?: null, ':year' => $form['year'],
                   ':price' => $price, ':mileage' => $mileage, ':cond' => $form['condition'], ':body' => $d['body_type'], ':doors' => $d['doors'] ?: null,
                   ':trans' => $d['transmission'], ':fuel' => $d['fuel_type'], ':color' => mb_substr($form['color'], 0, 50), ':engine' => $d['engine_size'],
                   ':descr' => $form['description'], ':status' => $form['status'],
               ]);
            $carId = (int)$db->lastInsertId();

            if ($uploaded) {
                if (admin_save_uploaded_photos($db, $carId, false) === 0) throw new RuntimeException('None of the photos could be uploaded. Use JPG, PNG or WEBP files under 5MB.');
            } else {
                $dir = __DIR__ . '/../uploads/cars/';
                foreach ($reuse as $i => $path) {
                    if (strpos($path, 'uploads/cars/') === 0 && is_file(__DIR__ . '/../' . $path)) {   // a car's own upload: give this car its own copy
                        $copy = 'uploads/cars/car_' . $carId . '_' . bin2hex(random_bytes(6)) . '.' . strtolower(pathinfo($path, PATHINFO_EXTENSION));
                        if (!@copy(__DIR__ . '/../' . $path, __DIR__ . '/../' . $copy)) continue;
                        $path = $copy;
                    }
                    store_save_car_image($db, $carId, $path, $i === 0, $i);
                }
            }
            $db->commit();
            header('Location: cars.php?added=' . $carId);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('add-car: ' . $e->getMessage());
            $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Could not save the car. Please try again.';
        }
    }
}

admin_header('Add a car', 'add');
?>

<nav class="breadcrumbs"><a href="cars.php">Cars</a><span aria-hidden="true">/</span><span>Add a car</span></nav>
<h1 class="page-title">Add a car</h1>
<p class="page-subtitle">Pick the car and we fill in the specifications, photos and 3D model for you. You only add what's unique to this car.</p>

<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

<form method="post" enctype="multipart/form-data" class="addcar" data-addcar>

    <!-- 1. Model -->
    <section class="card addcar-step">
        <div class="addcar-step-head"><span class="addcar-num">1</span><h2>Which car is it?</h2></div>
        <?php foreach ($tree as $b): if (!$b['models']) continue; ?>
            <h3 class="addcar-brand"><?php echo store_e($b['name']); ?></h3>
            <div class="addcar-models">
                <?php foreach ($b['models'] as $mid => $m): if (empty($versions[$mid])) continue; ?>
                    <label class="addcar-model">
                        <input type="radio" name="model_id" value="<?php echo (int)$mid; ?>"<?php echo $form['model_id'] === (int)$mid ? ' checked' : ''; ?> required>
                        <span class="addcar-model-img"><?php if ($m['photo']): ?><img src="<?php echo store_e(store_url($m['photo'])); ?>" alt="" loading="lazy"><?php endif; ?></span>
                        <span class="addcar-model-name"><?php echo store_e($m['name']); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <div class="addcar-missing">
            <?php echo store_icon('spark', 20); ?>
            <div><strong>Car not in the list?</strong><br><small>Ask us to add it. We set up the full specifications, photos and the 3D model, then it appears here.</small></div>
            <a class="btn btn-secondary btn-sm" href="request-model.php">Request a new model</a>
        </div>
    </section>

    <!-- 2. Version -->
    <section class="card addcar-step" data-step="version">
        <div class="addcar-step-head"><span class="addcar-num">2</span><h2>Which version?</h2></div>
        <p class="muted small addcar-hint" data-hint-model>Choose the car above first.</p>
        <div class="addcar-versions">
            <?php foreach ($versions as $mid => $list): foreach ($list as $v):
                $guess = $v['price_from'] ?: $v['last_price']; ?>
                <label class="addcar-version" data-model="<?php echo (int)$mid; ?>">
                    <input type="radio" name="version_id" value="<?php echo (int)$v['version_id']; ?>" data-price="<?php echo $guess ? (int)$guess : ''; ?>"<?php echo $form['version_id'] === (int)$v['version_id'] ? ' checked' : ''; ?>>
                    <span><strong><?php echo store_e($v['name']); ?></strong><?php if ($guess): ?><small>Last listed at <?php echo store_price($guess); ?></small><?php endif; ?></span>
                </label>
            <?php endforeach; endforeach; ?>
        </div>
        <p class="muted small" data-version-missing hidden>Version not listed? <a href="request-model.php" data-request-link>Ask us to add it</a>.</p>
        <p class="addcar-auto" data-auto hidden><?php echo store_icon('check', 16); ?> Specifications, engine, gearbox, fuel, body type, photos and 3D model are filled in automatically.</p>
    </section>

    <!-- 3. This car -->
    <section class="card addcar-step" data-step="details">
        <div class="addcar-step-head"><span class="addcar-num">3</span><h2>About this car</h2></div>

        <div class="addcar-grid">
            <div><label for="ac-price">Price (₵) *</label><input id="ac-price" name="price" inputmode="decimal" placeholder="e.g. 495000" value="<?php echo store_e($form['price']); ?>" required data-price-input></div>
            <div><label for="ac-year">Year *</label><input id="ac-year" name="year" type="number" min="1990" max="<?php echo date('Y') + 1; ?>" value="<?php echo (int)$form['year']; ?>" required></div>
        </div>

        <label class="addcar-label">Condition</label>
        <div class="seg" role="radiogroup" aria-label="Condition">
            <?php foreach (ADMIN_CONDITIONS as $k => $label): ?>
                <label><input type="radio" name="condition" value="<?php echo $k; ?>"<?php echo $form['condition'] === $k ? ' checked' : ''; ?> data-condition><span><?php echo store_e($label); ?></span></label>
            <?php endforeach; ?>
        </div>
        <div class="addcar-mileage" data-mileage<?php echo $form['condition'] === 'new' ? ' hidden' : ''; ?>>
            <label for="ac-km">Mileage (km) *</label><input id="ac-km" name="mileage" inputmode="numeric" placeholder="e.g. 42000" value="<?php echo store_e($form['mileage']); ?>">
        </div>

        <label class="addcar-label" for="ac-colour">Colour *</label>
        <div class="addcar-swatches" data-swatches>
            <?php foreach ($colours as $mid => $list): foreach ($list as $c): ?>
                <button type="button" class="addcar-swatch" data-model="<?php echo (int)$mid; ?>" data-colour="<?php echo store_e($c['name']); ?>" title="<?php echo store_e($c['name']); ?>"
                        style="background:<?php echo $c['hex2'] ? 'linear-gradient(180deg,' . store_e($c['hex2']) . ' 0 50%,' . store_e($c['hex']) . ' 50% 100%)' : store_e($c['hex']); ?>"></button>
            <?php endforeach; endforeach; ?>
        </div>
        <input id="ac-colour" name="color" maxlength="50" placeholder="Tap a colour above or type it" value="<?php echo store_e($form['color']); ?>" required data-colour-input>

        <details class="addcar-more">
            <summary>Photos &amp; notes <small class="muted">(optional)</small></summary>
            <p class="muted small">Leave empty to use the model's photos. Add your own to show this exact car.</p>
            <label class="upload-box">
                <?php echo store_icon('plus', 22); ?><span>Add photos of this car</span>
                <small>JPG, PNG or WEBP · up to 5MB each. The first one becomes the main photo.</small>
                <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple data-preview="preview">
            </label>
            <div class="photo-grid" id="preview"></div>
            <label for="ac-notes" style="margin-top:1rem;display:block;">Notes for buyers</label>
            <textarea id="ac-notes" name="description" rows="3" maxlength="4000" placeholder="e.g. One owner, full service history"><?php echo store_e($form['description']); ?></textarea>
        </details>

        <div class="addcar-save">
            <div class="seg seg-sm" role="radiogroup" aria-label="Visibility">
                <label><input type="radio" name="status" value="available"<?php echo $form['status'] !== 'removed' ? ' checked' : ''; ?>><span>Put on sale now</span></label>
                <label><input type="radio" name="status" value="removed"<?php echo $form['status'] === 'removed' ? ' checked' : ''; ?>><span>Save as hidden</span></label>
            </div>
            <button class="btn btn-primary btn-lg" type="submit"><?php echo store_icon('check', 18); ?> Add car</button>
        </div>
    </section>
</form>

<script>
// Show only the versions and colours of the chosen model, prefill the price, and reveal mileage for used cars.
(function () {
    var form = document.querySelector('[data-addcar]');
    if (!form) return;
    var price = form.querySelector('[data-price-input]'), priceTouched = price.value !== '';
    price.addEventListener('input', function () { priceTouched = true; });
    function model() { var m = form.querySelector('input[name="model_id"]:checked'); return m ? m.value : ''; }
    function sync(scroll) {
        var mid = model();
        var any = false;
        form.querySelectorAll('.addcar-version').forEach(function (v) {
            var on = v.dataset.model === mid; v.hidden = !on; if (on) any = true;
            if (!on) v.querySelector('input').checked = false;
        });
        form.querySelector('[data-hint-model]').hidden = !!mid;
        form.querySelector('[data-version-missing]').hidden = !any;
        form.querySelector('[data-request-link]').href = 'request-model.php' + (mid ? '?model=' + mid : '');
        var sw = 0;
        form.querySelectorAll('.addcar-swatch').forEach(function (s) { var on = s.dataset.model === mid; s.hidden = !on; if (on) sw++; });
        form.querySelector('[data-swatches]').hidden = sw === 0;
        form.querySelector('[data-auto]').hidden = !form.querySelector('input[name="version_id"]:checked');
        if (scroll && mid) form.querySelector('[data-step="version"]').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    form.addEventListener('change', function (e) {
        var t = e.target;
        if (t.name === 'model_id') sync(true);
        if (t.name === 'version_id') {
            if (!priceTouched && t.dataset.price) price.value = t.dataset.price;
            form.querySelector('[data-auto]').hidden = false;
            form.querySelector('[data-step="details"]').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        if (t.matches('[data-condition]')) form.querySelector('[data-mileage]').hidden = t.value === 'new';
    });
    form.querySelectorAll('.addcar-swatch').forEach(function (s) {
        s.addEventListener('click', function () {
            form.querySelector('[data-colour-input]').value = s.dataset.colour;
            form.querySelectorAll('.addcar-swatch').forEach(function (x) { x.classList.toggle('is-on', x === s); });
        });
    });
    form.querySelectorAll('input[data-preview]').forEach(function (input) {
        input.addEventListener('change', function () {
            var box = document.getElementById(input.dataset.preview); box.innerHTML = '';
            Array.prototype.forEach.call(input.files, function (file, i) {
                var div = document.createElement('div'); div.className = 'photo';
                div.innerHTML = '<img alt="">' + (i === 0 ? '<span class="chip">Main</span>' : '');
                div.querySelector('img').src = URL.createObjectURL(file); box.appendChild(div);
            });
        });
    });
    sync(false);
})();
</script>

<?php admin_footer(); ?>
