<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Edit a car, the simple way: price, condition, mileage, colour, notes, photos and whether it's on sale.
// The version links the car to the catalogue (specifications, photos, 3D model); changing it updates the
// technical details automatically. Trim, body type, gearbox, fuel, engine and doors sit under "Advanced".
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

$carId = (int)($_GET['id'] ?? 0);
$stmt = $db->prepare("SELECT * FROM cars WHERE car_id = :id");
$stmt->execute([':id' => $carId]);
$car = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$car) {
    admin_header('Car not found', 'cars');
    store_empty('car', 'Car not found', 'This car may have been deleted.', 'admin/cars.php', 'Back to cars');
    admin_footer();
    exit;
}

// Catalogue: models and their versions, and the colours of this car's model
$tree = store_brand_tree();
$models = [];     // model_id => ['name', 'brand', 'body_type']
foreach ($tree as $b) foreach ($b['models'] as $mid => $m) $models[$mid] = ['name' => $m['name'], 'brand' => $b['name'], 'body_type' => $m['body_type']];
$versions = [];   // version_id => row
foreach ($db->query("SELECT version_id, model_id, name, specs FROM model_versions ORDER BY model_id, sort_order, version_id") as $v) $versions[(int)$v['version_id']] = $v;
$colStmt = $db->prepare("SELECT name, hex, hex2 FROM model_colors WHERE model_id = :m ORDER BY sort_order, color_id");
$colStmt->execute([':m' => (int)$car['model_id']]);
$colours = $colStmt->fetchAll(PDO::FETCH_ASSOC);

function load_photos(PDO $db, int $carId): array {
    $stmt = $db->prepare("SELECT image_id, image_path, is_primary FROM images WHERE item_type = 'car' AND item_id = :id
                          ORDER BY is_primary DESC, display_order ASC, image_id ASC");
    $stmt->execute([':id' => $carId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$errors = [];
$notice = $_GET['saved'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'save';
    try {
        // ---------- Photos: make main / delete ----------
        if ($action === 'delete_photo' || $action === 'main_photo') {
            $imageId = (int)($_POST['image_id'] ?? 0);
            $stmt = $db->prepare("SELECT image_id, image_path, is_primary FROM images WHERE image_id = :iid AND item_type = 'car' AND item_id = :cid");
            $stmt->execute([':iid' => $imageId, ':cid' => $carId]);
            $photo = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($photo && $action === 'main_photo') {
                $db->prepare("UPDATE images SET is_primary = 0 WHERE item_type = 'car' AND item_id = :cid")->execute([':cid' => $carId]);
                $db->prepare("UPDATE images SET is_primary = 1 WHERE image_id = :iid")->execute([':iid' => $imageId]);
                header("Location: edit-car.php?id={$carId}&saved=photo");
                exit;
            }
            if ($photo && $action === 'delete_photo') {
                if (count(load_photos($db, $carId)) <= 1) {
                    $errors[] = 'Keep at least one photo. Add another photo first, then delete this one.';
                } else {
                    $db->prepare("DELETE FROM images WHERE image_id = :iid")->execute([':iid' => $imageId]);
                    // Remove the file only if it was uploaded for this car (shared catalogue photos stay)
                    $file = realpath(__DIR__ . '/../' . $photo['image_path']);
                    $uploads = realpath(__DIR__ . '/../uploads/cars');
                    if ($file && $uploads && strpos($file, $uploads) === 0) {
                        $still = $db->prepare("SELECT COUNT(*) FROM images WHERE image_path = :p");
                        $still->execute([':p' => $photo['image_path']]);
                        if (!(int)$still->fetchColumn()) @unlink($file);
                    }
                    if ((int)$photo['is_primary'] === 1) {
                        $db->prepare("UPDATE images SET is_primary = 1 WHERE item_type = 'car' AND item_id = :cid ORDER BY display_order ASC, image_id ASC LIMIT 1")
                           ->execute([':cid' => $carId]);
                    }
                    header("Location: edit-car.php?id={$carId}&saved=photo_deleted");
                    exit;
                }
            }
        }

        // ---------- Save ----------
        if ($action === 'save') {
            $in = fn($k) => trim((string)($_POST[$k] ?? ''));
            $new = $car;
            $new['price'] = (float)preg_replace('/[^\d.]/', '', $in('price'));
            $new['year'] = (int)$in('year');
            $new['condition'] = isset(ADMIN_CONDITIONS[$in('condition')]) ? $in('condition') : $car['condition'];
            $new['mileage'] = $new['condition'] === 'new' ? 0 : (int)preg_replace('/\D/', '', $in('mileage'));
            $new['color'] = mb_substr($in('color'), 0, 50);
            $new['description'] = $in('description');
            $new['status'] = isset(ADMIN_STATUSES[$in('status')]) ? $in('status') : $car['status'];

            if ($new['price'] <= 0) $errors[] = 'Enter the price.';
            if ($new['year'] < 1990 || $new['year'] > (int)date('Y') + 1) $errors[] = 'Enter a valid year.';
            if ($new['condition'] !== 'new' && $in('mileage') === '') $errors[] = 'Enter the mileage for a used car.';
            if ($new['color'] === '') $errors[] = 'Enter the colour.';
            if (mb_strlen($new['description']) > 4000) $errors[] = 'Keep the notes under 4,000 characters.';

            $vid = (int)$in('version_id');
            if ($vid && $vid !== (int)$car['version_id'] && isset($versions[$vid]) && isset($models[(int)$versions[$vid]['model_id']])) {
                // New version: link to it and take its details from the catalogue
                $mid = (int)$versions[$vid]['model_id'];
                $d = admin_version_details($db, $models[$mid], $versions[$vid], $carId);
                $new = array_merge($new, ['version_id' => $vid, 'model_id' => $mid, 'brand' => $models[$mid]['brand'], 'model' => $models[$mid]['name'],
                                          'trim_level' => $d['trim_level'], 'body_type' => $d['body_type'], 'transmission' => $d['transmission'],
                                          'fuel_type' => $d['fuel_type'], 'engine_size' => $d['engine_size'], 'doors' => $d['doors']]);
            } else {
                // Same version: the "Advanced" fields can be corrected by hand
                $new['trim_level'] = mb_substr($in('trim_level'), 0, 80);
                $new['body_type'] = isset(STORE_BODY_TYPES[$in('body_type')]) ? $in('body_type') : $car['body_type'];
                $new['transmission'] = isset(ADMIN_TRANSMISSIONS[$in('transmission')]) ? $in('transmission') : $car['transmission'];
                $new['fuel_type'] = isset(ADMIN_FUELS[$in('fuel_type')]) ? $in('fuel_type') : $car['fuel_type'];
                $new['engine_size'] = mb_substr($in('engine_size'), 0, 50);
                $new['doors'] = $in('doors') === '' ? null : max(0, min(10, (int)$in('doors')));
            }

            if (!$errors) {
                $db->prepare("UPDATE cars SET model_id = :model_id, version_id = :version_id, brand = :brand, model = :model, trim_level = :trim, year = :year,
                                              price = :price, mileage = :mileage, `condition` = :cond, body_type = :body, doors = :doors, transmission = :trans,
                                              fuel_type = :fuel, color = :color, engine_size = :engine, description = :descr, status = :status, approval_status = 'approved'
                              WHERE car_id = :id")
                   ->execute([':model_id' => $new['model_id'], ':version_id' => $new['version_id'], ':brand' => $new['brand'], ':model' => $new['model'],
                              ':trim' => $new['trim_level'] !== '' ? $new['trim_level'] : null, ':year' => $new['year'], ':price' => $new['price'],
                              ':mileage' => $new['mileage'], ':cond' => $new['condition'], ':body' => $new['body_type'], ':doors' => $new['doors'],
                              ':trans' => $new['transmission'], ':fuel' => $new['fuel_type'], ':color' => $new['color'], ':engine' => $new['engine_size'],
                              ':descr' => $new['description'], ':status' => $new['status'], ':id' => $carId]);
                $existing = load_photos($db, $carId);
                admin_save_uploaded_photos($db, $carId, !empty($existing), count($existing));
                header("Location: edit-car.php?id={$carId}&saved=1");
                exit;
            }
            $car = $new;
        }
    } catch (Exception $e) {
        error_log('edit-car: ' . $e->getMessage());
        $errors[] = 'Could not save the changes. Please try again.';
    }
}

$photos = load_photos($db, $carId);
$current = $versions[(int)$car['version_id']] ?? null;
admin_header('Edit ' . store_car_title($car), 'cars');
?>

<nav class="breadcrumbs"><a href="cars.php">Cars</a><span aria-hidden="true">/</span><span><?php echo store_e(store_car_title($car)); ?></span></nav>

<div class="page-head">
    <div>
        <h1 class="page-title"><?php echo store_e(store_car_title($car)); ?></h1>
        <p class="page-subtitle">Car #<?php echo (int)$car['car_id']; ?> · added <?php echo store_e(date('j M Y', strtotime($car['created_at']))); ?> · <?php echo store_status_badge($car['status']); ?></p>
    </div>
    <?php if ($car['status'] === 'available'): ?>
        <a class="btn btn-secondary" href="../car-details.php?id=<?php echo (int)$car['car_id']; ?>" target="_blank"><?php echo store_icon('store', 16); ?> View in shop</a>
    <?php endif; ?>
</div>

<?php if ($notice === '1'): ?><div class="alert alert-success"><?php echo store_icon('check', 18); ?> Changes saved.</div><?php endif; ?>
<?php if ($notice === 'photo'): ?><div class="alert alert-success"><?php echo store_icon('check', 18); ?> Main photo updated.</div><?php endif; ?>
<?php if ($notice === 'photo_deleted'): ?><div class="alert alert-success"><?php echo store_icon('check', 18); ?> Photo deleted.</div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

<div class="admin-form">
    <form method="post" enctype="multipart/form-data" id="car-form" class="addcar" data-editcar>
        <input type="hidden" name="action" value="save">

        <section class="card addcar-step">
            <div class="addcar-step-head"><h2>Price &amp; condition</h2></div>
            <div class="addcar-grid">
                <div><label for="ec-price">Price (₵) *</label><input id="ec-price" name="price" inputmode="decimal" value="<?php echo store_e(rtrim(rtrim(number_format((float)$car['price'], 2, '.', ''), '0'), '.')); ?>" required></div>
                <div><label for="ec-year">Year *</label><input id="ec-year" name="year" type="number" min="1990" max="<?php echo date('Y') + 1; ?>" value="<?php echo (int)$car['year']; ?>" required></div>
            </div>
            <label class="addcar-label">Condition</label>
            <div class="seg" role="radiogroup" aria-label="Condition">
                <?php foreach (ADMIN_CONDITIONS as $k => $label): ?>
                    <label><input type="radio" name="condition" value="<?php echo $k; ?>"<?php echo $car['condition'] === $k ? ' checked' : ''; ?> data-condition><span><?php echo store_e($label); ?></span></label>
                <?php endforeach; ?>
            </div>
            <div class="addcar-mileage" data-mileage<?php echo $car['condition'] === 'new' ? ' hidden' : ''; ?>>
                <label for="ec-km">Mileage (km) *</label><input id="ec-km" name="mileage" inputmode="numeric" value="<?php echo $car['condition'] === 'new' ? '' : (int)$car['mileage']; ?>">
            </div>

            <label class="addcar-label" for="ec-colour">Colour *</label>
            <?php if ($colours): ?>
                <div class="addcar-swatches">
                    <?php foreach ($colours as $c): ?>
                        <button type="button" class="addcar-swatch<?php echo strcasecmp($c['name'], (string)$car['color']) === 0 ? ' is-on' : ''; ?>" data-colour="<?php echo store_e($c['name']); ?>" title="<?php echo store_e($c['name']); ?>"
                                style="background:<?php echo $c['hex2'] ? 'linear-gradient(180deg,' . store_e($c['hex2']) . ' 0 50%,' . store_e($c['hex']) . ' 50% 100%)' : store_e($c['hex']); ?>"></button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <input id="ec-colour" name="color" maxlength="50" value="<?php echo store_e($car['color']); ?>" required data-colour-input>

            <label class="addcar-label" for="ec-notes" style="margin-top:1rem;">Notes for buyers <small class="muted">(optional)</small></label>
            <textarea id="ec-notes" name="description" rows="3" maxlength="4000" placeholder="e.g. One owner, full service history"><?php echo store_e($car['description']); ?></textarea>
        </section>

        <section class="card addcar-step">
            <div class="addcar-step-head"><h2>Version</h2></div>
            <p class="muted small" style="margin-top:-0.4rem;">The version links this car to its specifications, photos and 3D model. Pick another one only if the car was listed under the wrong version.</p>
            <select name="version_id" aria-label="Version">
                <?php foreach ($tree as $b): foreach ($b['models'] as $mid => $m):
                    $list = array_filter($versions, fn($v) => (int)$v['model_id'] === (int)$mid);
                    if (!$list) continue; ?>
                    <optgroup label="<?php echo store_e($b['name'] . ' ' . $m['name']); ?>">
                        <?php foreach ($list as $vid => $v): ?>
                            <option value="<?php echo (int)$vid; ?>"<?php echo (int)$car['version_id'] === (int)$vid ? ' selected' : ''; ?>><?php echo store_e($v['name']); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; endforeach; ?>
            </select>
            <p class="addcar-auto"><?php echo store_icon('check', 16); ?> Specifications and the 3D model come from this version automatically.</p>

            <details class="addcar-more">
                <summary>Advanced <small class="muted">(rarely needed)</small></summary>
                <p class="muted small">These are filled in from the version. Change them only to correct this one car.</p>
                <div class="addcar-grid">
                    <div><label for="ec-trim">Trim name</label><input id="ec-trim" name="trim_level" maxlength="80" value="<?php echo store_e($car['trim_level']); ?>"></div>
                    <div><label for="ec-body">Body type</label><select id="ec-body" name="body_type"><?php echo admin_options(STORE_BODY_TYPES, (string)$car['body_type']); ?></select></div>
                    <div><label for="ec-gear">Gearbox</label><select id="ec-gear" name="transmission"><?php echo admin_options(ADMIN_TRANSMISSIONS, (string)$car['transmission']); ?></select></div>
                    <div><label for="ec-fuel">Fuel</label><select id="ec-fuel" name="fuel_type"><?php echo admin_options(ADMIN_FUELS, (string)$car['fuel_type']); ?></select></div>
                    <div><label for="ec-engine">Engine size</label><input id="ec-engine" name="engine_size" maxlength="50" value="<?php echo store_e($car['engine_size']); ?>"></div>
                    <div><label for="ec-doors">Doors</label><input id="ec-doors" name="doors" type="number" min="0" max="10" value="<?php echo store_e($car['doors']); ?>"></div>
                </div>
            </details>
        </section>
    </form>

    <aside>
        <section class="card">
            <h2>On the shop</h2>
            <div class="seg seg-sm seg-col" role="radiogroup" aria-label="Status">
                <?php foreach (ADMIN_STATUSES as $k => $label): ?>
                    <label><input type="radio" name="status" value="<?php echo $k; ?>" form="car-form"<?php echo $car['status'] === $k ? ' checked' : ''; ?>><span><?php echo store_e($label); ?></span></label>
                <?php endforeach; ?>
            </div>
            <p class="muted small" style="margin:0.2rem 0 0;">“Hidden” takes the car off the shop without deleting it.</p>
            <button class="btn btn-primary btn-lg btn-block" type="submit" form="car-form" style="margin-top:1rem;"><?php echo store_icon('check', 18); ?> Save changes</button>
        </section>

        <section class="card">
            <h2>Photos</h2>
            <div class="photo-grid">
                <?php foreach ($photos as $ph): ?>
                    <div class="photo">
                        <img src="<?php echo store_e(store_url($ph['image_path'])); ?>" alt="">
                        <?php if ($ph['is_primary']): ?><span class="chip">Main</span><?php endif; ?>
                        <div class="photo-actions">
                            <?php if (!$ph['is_primary']): ?>
                                <form method="post"><input type="hidden" name="action" value="main_photo"><input type="hidden" name="image_id" value="<?php echo (int)$ph['image_id']; ?>">
                                    <button type="submit" title="Make main photo" aria-label="Make main photo"><?php echo store_icon('star', 14); ?></button></form>
                            <?php endif; ?>
                            <?php if (count($photos) > 1): ?>
                                <form method="post" data-confirm="Delete this photo?"><input type="hidden" name="action" value="delete_photo"><input type="hidden" name="image_id" value="<?php echo (int)$ph['image_id']; ?>">
                                    <button type="submit" title="Delete photo" aria-label="Delete photo"><?php echo store_icon('trash', 14); ?></button></form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <label class="upload-box" style="margin-top:0.9rem;">
                <?php echo store_icon('plus', 22); ?><span>Add photos</span>
                <small>Saved when you click “Save changes”.</small>
                <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple form="car-form" data-preview="preview">
            </label>
            <div class="photo-grid" id="preview"></div>
        </section>
    </aside>
</div>

<script>
(function () {
    var form = document.querySelector('[data-editcar]');
    if (!form) return;
    form.addEventListener('change', function (e) {
        if (e.target.matches('[data-condition]')) form.querySelector('[data-mileage]').hidden = e.target.value === 'new';
    });
    form.querySelectorAll('.addcar-swatch').forEach(function (s) {
        s.addEventListener('click', function () {
            form.querySelector('[data-colour-input]').value = s.dataset.colour;
            form.querySelectorAll('.addcar-swatch').forEach(function (x) { x.classList.toggle('is-on', x === s); });
        });
    });
    document.querySelectorAll('input[data-preview]').forEach(function (input) {
        input.addEventListener('change', function () {
            var box = document.getElementById(input.dataset.preview); box.innerHTML = '';
            Array.prototype.forEach.call(input.files, function (file) {
                var div = document.createElement('div'); div.className = 'photo';
                div.innerHTML = '<img alt="">'; div.querySelector('img').src = URL.createObjectURL(file); box.appendChild(div);
            });
        });
    });
})();
</script>

<?php admin_footer(); ?>
