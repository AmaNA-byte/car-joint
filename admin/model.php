<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Edit a model's showcase: tagline, description and available colours (with photos).
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

$modelId = (int)($_GET['id'] ?? 0);
$stmt = $db->prepare("
    SELECT m.*, b.name AS brand, b.slug AS brand_slug
    FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
    WHERE m.model_id = :id
");
$stmt->execute([':id' => $modelId]);
$model = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$model) {
    admin_header('Model not found', 'brands');
    store_empty('car', 'Model not found', 'It may have been deleted.', 'admin/brands.php', 'Back to brands & models');
    admin_footer();
    exit;
}

function valid_hex(?string $v): ?string {
    $v = trim((string)$v);
    return preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtoupper($v) : null;
}

// Saves an uploaded colour photo; returns its path or null.
function save_colour_photo(int $modelId, string $field): ?string {
    if (($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;
    if ($_FILES[$field]['size'] > 5 * 1024 * 1024) throw new RuntimeException('Photos must be under 5MB.');
    $ext = strtolower(pathinfo($_FILES[$field]['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || @getimagesize($_FILES[$field]['tmp_name']) === false) {
        throw new RuntimeException('Use a JPG, PNG or WEBP photo.');
    }
    $dir = __DIR__ . '/../uploads/models/';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = 'model_' . $modelId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($_FILES[$field]['tmp_name'], $dir . $name)) throw new RuntimeException('Could not save the photo.');
    return 'uploads/models/' . $name;
}

// Saves one uploaded file from $_FILES[$field] (or $_FILES[$field][...][$index]). Returns path or null.
function save_model_upload(int $modelId, string $field, string $kind = 'image', ?int $index = null): ?string {
    $f = $_FILES[$field] ?? null;
    if (!$f) return null;
    $err  = $index === null ? $f['error'] : ($f['error'][$index] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) return null;
    $tmp  = $index === null ? $f['tmp_name'] : $f['tmp_name'][$index];
    $orig = $index === null ? $f['name'] : $f['name'][$index];
    $size = $index === null ? $f['size'] : $f['size'][$index];
    $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));

    if ($kind === 'pdf') {
        if ($size > 10 * 1024 * 1024) throw new RuntimeException('Datasheets must be under 10MB.');
        $mime = function_exists('mime_content_type') ? mime_content_type($tmp) : 'application/pdf';
        if ($ext !== 'pdf' || $mime !== 'application/pdf') throw new RuntimeException('The datasheet must be a PDF file.');
    } else {
        if ($size > 8 * 1024 * 1024) throw new RuntimeException('Photos must be under 8MB.');
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || @getimagesize($tmp) === false) {
            throw new RuntimeException('Use JPG, PNG or WEBP photos.');
        }
    }
    $dir = __DIR__ . '/../uploads/models/';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = ($kind === 'pdf' ? 'datasheet_' : 'model_') . $modelId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($tmp, $dir . $name)) throw new RuntimeException('Could not save the file.');
    return 'uploads/models/' . $name;
}

function delete_colour_photo(?string $path): void {
    if (!$path) return;
    $file = realpath(__DIR__ . '/../' . $path);
    $dir = realpath(__DIR__ . '/../uploads/models');
    if ($file && $dir && strpos($file, $dir) === 0) @unlink($file);
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save_info') {
            $db->prepare("UPDATE car_models SET tagline = :t, description = :d WHERE model_id = :id")->execute([
                ':t' => trim($_POST['tagline'] ?? '') ?: null,
                ':d' => trim($_POST['description'] ?? '') ?: null,
                ':id' => $modelId,
            ]);
            $_SESSION['model_notice'] = 'Description saved.';
        }

        if ($action === 'add_color' || $action === 'update_color') {
            $name = trim($_POST['name'] ?? '');
            $hex = valid_hex($_POST['hex'] ?? '');
            $hex2 = !empty($_POST['two_tone']) ? valid_hex($_POST['hex2'] ?? '') : null;
            if ($name === '') throw new RuntimeException('Enter a colour name.');
            if (!$hex) throw new RuntimeException('Pick a colour.');

            if ($action === 'add_color') {
                $photo = save_colour_photo($modelId, 'photo');
                $order = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM model_colors WHERE model_id = " . $modelId)->fetchColumn();
                $db->prepare("INSERT INTO model_colors (model_id, name, hex, hex2, image_url, sort_order) VALUES (:m, :n, :h, :h2, :img, :o)")
                   ->execute([':m' => $modelId, ':n' => $name, ':h' => $hex, ':h2' => $hex2, ':img' => $photo, ':o' => $order]);
                $_SESSION['model_notice'] = "Colour “{$name}” added.";
            } else {
                $colorId = (int)$_POST['color_id'];
                $old = $db->query("SELECT image_url FROM model_colors WHERE color_id = {$colorId} AND model_id = {$modelId}")->fetchColumn();
                $photo = save_colour_photo($modelId, 'photo_' . $colorId);
                if ($photo || !empty($_POST['remove_photo'])) delete_colour_photo($old ?: null);
                $img = $photo ?: (!empty($_POST['remove_photo']) ? null : ($old ?: null));
                $db->prepare("UPDATE model_colors SET name = :n, hex = :h, hex2 = :h2, image_url = :img, sort_order = :o WHERE color_id = :c AND model_id = :m")
                   ->execute([':n' => $name, ':h' => $hex, ':h2' => $hex2, ':img' => $img, ':o' => (int)($_POST['sort_order'] ?? 0), ':c' => $colorId, ':m' => $modelId]);
                $_SESSION['model_notice'] = "Colour “{$name}” saved.";
            }
        }

        if ($action === 'upload_hero' || $action === 'remove_hero') {
            $old = $db->query("SELECT hero_image FROM car_models WHERE model_id = {$modelId}")->fetchColumn();
            $new = $action === 'upload_hero' ? save_model_upload($modelId, 'hero') : null;
            if ($action === 'upload_hero' && !$new) throw new RuntimeException('Choose a photo to upload.');
            $db->prepare("UPDATE car_models SET hero_image = :img WHERE model_id = :id")->execute([':img' => $new, ':id' => $modelId]);
            delete_colour_photo($old ?: null);
            $_SESSION['model_notice'] = $new ? 'Banner photo updated.' : 'Banner photo removed.';
        }

        if ($action === 'add_photos') {
            $added = 0;
            $order = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM model_gallery WHERE model_id = {$modelId}")->fetchColumn();
            foreach (array_keys($_FILES['photos']['name'] ?? []) as $i) {
                if ($path = save_model_upload($modelId, 'photos', 'image', $i)) {
                    $db->prepare("INSERT INTO model_gallery (model_id, image_url, sort_order) VALUES (:m, :u, :o)")
                       ->execute([':m' => $modelId, ':u' => $path, ':o' => ++$order]);
                    $added++;
                }
            }
            if (!$added) throw new RuntimeException('Choose one or more photos to upload.');
            $_SESSION['model_notice'] = $added . ' photo' . ($added === 1 ? '' : 's') . ' added to the gallery.';
        }

        if ($action === 'update_photo') {
            $db->prepare("UPDATE model_gallery SET caption = :c, sort_order = :o WHERE photo_id = :p AND model_id = :m")->execute([
                ':c' => mb_substr(trim($_POST['caption'] ?? ''), 0, 160) ?: null, ':o' => (int)($_POST['sort_order'] ?? 0),
                ':p' => (int)$_POST['photo_id'], ':m' => $modelId,
            ]);
            $_SESSION['model_notice'] = 'Photo saved.';
        }

        if ($action === 'delete_photo') {
            $photoId = (int)$_POST['photo_id'];
            $old = $db->query("SELECT image_url FROM model_gallery WHERE photo_id = {$photoId} AND model_id = {$modelId}")->fetchColumn();
            $db->prepare("DELETE FROM model_gallery WHERE photo_id = :p AND model_id = :m")->execute([':p' => $photoId, ':m' => $modelId]);
            delete_colour_photo($old ?: null);
            $_SESSION['model_notice'] = 'Photo deleted.';
        }

        if ($action === 'add_version' || $action === 'update_version') {
            $name = trim($_POST['name'] ?? '');
            if ($name === '') throw new RuntimeException('Enter a version name, e.g. 1.0 Petrol Style AMT (Automatic).');
            $price = trim($_POST['price_from'] ?? '');
            $price = $price === '' ? null : (float)$price;
            $specs = [];
            foreach (STORE_SPEC_GROUPS as $g => $_) $specs[$g] = parse_spec_lines($_POST['spec_' . $g] ?? '');
            $specsJson = json_encode($specs, JSON_UNESCAPED_UNICODE);

            if ($action === 'add_version') {
                $img = save_model_upload($modelId, 'version_image');
                $pdf = save_model_upload($modelId, 'datasheet', 'pdf');
                $order = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM model_versions WHERE model_id = {$modelId}")->fetchColumn();
                $db->prepare("INSERT INTO model_versions (model_id, name, price_from, image_url, datasheet_url, specs, sort_order) VALUES (:m, :n, :p, :i, :d, :s, :o)")
                   ->execute([':m' => $modelId, ':n' => $name, ':p' => $price, ':i' => $img, ':d' => $pdf, ':s' => $specsJson, ':o' => $order]);
                $_SESSION['model_notice'] = "Version “{$name}” added.";
            } else {
                $vid = (int)$_POST['version_id'];
                $old = $db->query("SELECT image_url, datasheet_url FROM model_versions WHERE version_id = {$vid} AND model_id = {$modelId}")->fetch(PDO::FETCH_ASSOC);
                if (!$old) throw new RuntimeException('Version not found.');
                $img = save_model_upload($modelId, 'version_image_' . $vid);
                $pdf = save_model_upload($modelId, 'datasheet_' . $vid, 'pdf');
                if ($img || !empty($_POST['remove_image'])) delete_colour_photo($old['image_url']);
                if ($pdf || !empty($_POST['remove_datasheet'])) delete_colour_photo($old['datasheet_url']);
                $db->prepare("UPDATE model_versions SET name = :n, price_from = :p, image_url = :i, datasheet_url = :d, specs = :s, sort_order = :o WHERE version_id = :v AND model_id = :m")->execute([
                    ':n' => $name, ':p' => $price,
                    ':i' => $img ?: (!empty($_POST['remove_image']) ? null : $old['image_url']),
                    ':d' => $pdf ?: (!empty($_POST['remove_datasheet']) ? null : $old['datasheet_url']),
                    ':s' => $specsJson, ':o' => (int)($_POST['sort_order'] ?? 0), ':v' => $vid, ':m' => $modelId,
                ]);
                $_SESSION['model_notice'] = "Version “{$name}” saved.";
            }
        }

        if ($action === 'delete_version') {
            $vid = (int)$_POST['version_id'];
            $old = $db->query("SELECT image_url, datasheet_url FROM model_versions WHERE version_id = {$vid} AND model_id = {$modelId}")->fetch(PDO::FETCH_ASSOC);
            $db->prepare("DELETE FROM model_versions WHERE version_id = :v AND model_id = :m")->execute([':v' => $vid, ':m' => $modelId]);
            if ($old) { delete_colour_photo($old['image_url']); delete_colour_photo($old['datasheet_url']); }
            $_SESSION['model_notice'] = 'Version deleted.';
        }

        if ($action === 'add_interior' || $action === 'update_interior') {
            $name = mb_substr(trim($_POST['name'] ?? ''), 0, 80);
            if ($name === '') throw new RuntimeException('Enter a name for the interior, e.g. Black leather.');
            store_ensure_interiors_table($db);
            if ($action === 'add_interior') {
                $photo = save_model_upload($modelId, 'photo');
                if (!$photo) throw new RuntimeException('Choose a photo of this interior.');
                $order = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM model_interiors WHERE model_id = {$modelId}")->fetchColumn();
                $db->prepare("INSERT INTO model_interiors (model_id, name, image_url, sort_order) VALUES (:m, :n, :i, :o)")
                   ->execute([':m' => $modelId, ':n' => $name, ':i' => $photo, ':o' => $order]);
                $_SESSION['model_notice'] = "Interior “{$name}” added.";
            } else {
                $iid = (int)$_POST['interior_id'];
                $stmt = $db->prepare("SELECT image_url FROM model_interiors WHERE interior_id = :i AND model_id = :m");
                $stmt->execute([':i' => $iid, ':m' => $modelId]);
                $old = $stmt->fetchColumn();
                if ($old === false) throw new RuntimeException('Interior not found.');
                $photo = save_model_upload($modelId, 'photo_' . $iid);
                if ($photo) delete_colour_photo($old);
                $db->prepare("UPDATE model_interiors SET name = :n, image_url = :img, sort_order = :o WHERE interior_id = :i AND model_id = :m")
                   ->execute([':n' => $name, ':img' => $photo ?: $old, ':o' => (int)($_POST['sort_order'] ?? 0), ':i' => $iid, ':m' => $modelId]);
                $_SESSION['model_notice'] = "Interior “{$name}” saved.";
            }
        }

        if ($action === 'delete_interior') {
            $iid = (int)$_POST['interior_id'];
            store_ensure_interiors_table($db);
            $stmt = $db->prepare("SELECT image_url FROM model_interiors WHERE interior_id = :i AND model_id = :m");
            $stmt->execute([':i' => $iid, ':m' => $modelId]);
            $old = $stmt->fetchColumn();
            $db->prepare("DELETE FROM model_interiors WHERE interior_id = :i AND model_id = :m")->execute([':i' => $iid, ':m' => $modelId]);
            if ($old) delete_colour_photo($old);
            $_SESSION['model_notice'] = 'Interior deleted.';
        }

        if ($action === 'delete_color') {
            $colorId = (int)$_POST['color_id'];
            $old = $db->query("SELECT image_url FROM model_colors WHERE color_id = {$colorId} AND model_id = {$modelId}")->fetchColumn();
            $db->prepare("DELETE FROM model_colors WHERE color_id = :c AND model_id = :m")->execute([':c' => $colorId, ':m' => $modelId]);
            delete_colour_photo($old ?: null);
            $_SESSION['model_notice'] = 'Colour deleted.';
        }

        header('Location: model.php?id=' . $modelId . (!empty($_POST['anchor']) ? '#' . preg_replace('/[^a-z0-9-]/', '', $_POST['anchor']) : ''));
        exit;
    } catch (RuntimeException $e) {
        $errors[] = $e->getMessage();
    }
}

$notice = $_SESSION['model_notice'] ?? '';
unset($_SESSION['model_notice']);
$colors = store_model_colors($db, $modelId);
$gallery = store_model_gallery($db, $modelId);
$interiors = store_model_interiors($db, $modelId);
$versions = store_model_versions($db, $modelId);
$photoOrders = $db->query("SELECT photo_id, sort_order FROM model_gallery WHERE model_id = " . $modelId)->fetchAll(PDO::FETCH_KEY_PAIR);
$sortOrders = $db->query("SELECT color_id, sort_order FROM model_colors WHERE model_id = " . $modelId)->fetchAll(PDO::FETCH_KEY_PAIR);
$tall = in_array($model['body_type'], ['suv', 'truck', 'van', 'wagon'], true);
$shopHref = '../cars.php?brand=' . urlencode($model['brand_slug']) . '&model=' . urlencode($model['slug']);

$has3d = (int)$db->query("SELECT COUNT(*) FROM showroom_models WHERE model_id = " . $modelId . " AND glb_url IS NOT NULL AND glb_url <> ''")->fetchColumn() > 0;
$specCount = 0; foreach ($versions as $v) foreach ($v['specs'] as $rows) $specCount += count($rows);
$forSale = (int)$db->query("SELECT COUNT(*) FROM cars WHERE model_id = " . $modelId . " AND status = 'available'")->fetchColumn();
$heroPhoto = store_model_photos($db)[$modelId] ?? $model['hero_image'];

admin_header($model['brand'] . ' ' . $model['name'], 'brands');
?>

<nav class="breadcrumbs"><a href="brands.php">Brands &amp; models</a><span aria-hidden="true">/</span><span><?php echo store_e($model['brand'] . ' ' . $model['name']); ?></span></nav>
<section class="card mdl-head">
    <div class="mdl-head-img"><?php if ($heroPhoto): ?><img src="<?php echo store_e(store_url($heroPhoto)); ?>" alt=""><?php endif; ?></div>
    <div class="mdl-head-body">
        <h1 class="page-title"><?php echo store_e($model['brand'] . ' ' . $model['name']); ?></h1>
        <p class="muted"><?php echo count($versions); ?> <?php echo count($versions) === 1 ? 'version' : 'versions'; ?> · <?php echo $forSale; ?> for sale</p>
        <ul class="cat-ready">
            <li class="<?php echo $specCount ? 'ok' : 'no'; ?>"><?php echo store_icon($specCount ? 'check' : 'close', 12); ?> Specs</li>
            <li class="<?php echo $colors ? 'ok' : 'no'; ?>"><?php echo store_icon($colors ? 'check' : 'close', 12); ?> Colours</li>
            <li class="<?php echo ($gallery || $heroPhoto) ? 'ok' : 'no'; ?>"><?php echo store_icon(($gallery || $heroPhoto) ? 'check' : 'close', 12); ?> Photos</li>
            <li class="<?php echo $has3d ? 'ok' : 'no'; ?>"><?php echo store_icon($has3d ? 'check' : 'close', 12); ?> 3D</li>
        </ul>
        <div class="cat-actions">
            <a class="btn btn-primary btn-sm" href="add-car.php?model=<?php echo (int)$modelId; ?>"><?php echo store_icon('plus', 14); ?> Add a car</a>
            <a class="btn btn-secondary btn-sm" href="<?php echo store_e($shopHref); ?>" target="_blank"><?php echo store_icon('store', 14); ?> View in shop</a>
            <a class="btn btn-secondary btn-sm" href="showroom.php?model=<?php echo (int)$modelId; ?>#model-<?php echo (int)$modelId; ?>"><?php echo store_icon('car', 14); ?> 3D model</a>
        </div>
    </div>
</section>

<?php if ($notice): ?><div class="alert alert-success"><?php echo store_e($notice); ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

<nav class="mdl-tabs" aria-label="Model sections" data-model-tabs>
    <a href="#overview" data-tab="overview"><?php echo store_icon('info', 16); ?> Overview</a>
    <a href="#versions" data-tab="versions"><?php echo store_icon('book', 16); ?> Versions <small><?php echo count($versions); ?></small></a>
    <a href="#colours" data-tab="colours"><?php echo store_icon('spark', 16); ?> Colours <small><?php echo count($colors); ?></small></a>
    <a href="#photos" data-tab="photos"><?php echo store_icon('image', 16); ?> Photos <small><?php echo count($gallery) + count($interiors); ?></small></a>
</nav>

<form method="post" class="card" id="sec-description" data-panel="overview">
    <input type="hidden" name="action" value="save_info">
    <h2>Description</h2>
    <div class="form-group">
        <label for="tagline">Tagline (short, shown above the description)</label>
        <input id="tagline" type="text" name="tagline" maxlength="160" value="<?php echo store_e($model['tagline']); ?>" placeholder="e.g. The hybrid SUV built for everyday adventures">
    </div>
    <div class="form-group">
        <label for="description">Description</label>
        <textarea id="description" name="description" rows="4" placeholder="A few sentences about this model: what it's good at and who it suits."><?php echo store_e($model['description']); ?></textarea>
        <span class="muted small">Write this in your own words — don't copy text from manufacturer websites.</span>
    </div>
    <button class="btn btn-primary" type="submit">Save description</button>
</form>

<section class="card" id="sec-banner" data-panel="overview">
    <h2>Banner photo</h2>
    <p class="muted small" style="margin-top:-0.5rem;">The big photo at the top of the model page, behind the model name. A wide, landscape photo works best (at least 1600 × 900). Without one, the first gallery photo or a drawing is used.</p>
    <div class="banner-admin">
        <div class="banner-preview">
            <?php if ($model['hero_image']): ?>
                <img src="<?php echo store_e(store_img_src($model['hero_image'])); ?>" alt="">
            <?php else: ?>
                <span class="muted small">No banner photo yet</span>
            <?php endif; ?>
        </div>
        <div class="banner-actions">
            <form method="post" enctype="multipart/form-data" class="colour-line">
                <input type="hidden" name="action" value="upload_hero">
                <input type="hidden" name="anchor" value="sec-banner">
                <label class="file-inline"><?php echo store_icon('image', 14); ?> Choose photo<input type="file" name="hero" accept="image/jpeg,image/png,image/webp" required></label>
                <button class="btn btn-primary btn-sm" type="submit"><?php echo $model['hero_image'] ? 'Replace banner' : 'Upload banner'; ?></button>
            </form>
            <?php if ($model['hero_image']): ?>
                <form method="post" data-confirm="Remove the banner photo?">
                    <input type="hidden" name="action" value="remove_hero">
                    <input type="hidden" name="anchor" value="sec-banner">
                    <button class="btn btn-danger btn-sm" type="submit"><?php echo store_icon('trash', 14); ?> Remove</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="card" id="sec-colours" data-panel="colours">
    <h2>Colours</h2>
    <p class="muted small" style="margin-top:-0.5rem;">Customers click these to see the model in each colour. Upload your own photo for each colour (side or ¾ view on a white background looks best). Without a photo, a drawing in that colour is shown.</p>

    <?php if (empty($colors)): ?>
        <p class="muted">No colours yet. Add the first one below.</p>
    <?php endif; ?>

    <div class="colour-list">
        <?php foreach ($colors as $c): $fid = 'c' . (int)$c['color_id']; ?>
            <form method="post" enctype="multipart/form-data" class="colour-row" id="<?php echo $fid; ?>">
                <input type="hidden" name="action" value="update_color"><input type="hidden" name="anchor" value="sec-colours">
                <input type="hidden" name="color_id" value="<?php echo (int)$c['color_id']; ?>">
                <div class="colour-preview">
                    <?php if ($c['image_url']): ?>
                        <img src="<?php echo store_e(store_img_src($c['image_url'])); ?>" alt="">
                    <?php else: ?>
                        <span class="colour-chip" style="<?php echo store_e($c['hex2'] ? 'background: linear-gradient(180deg, ' . $c['hex2'] . ' 0 50%, ' . $c['hex'] . ' 50% 100%);' : 'background: ' . $c['hex'] . ';'); ?>" title="<?php echo store_e($c['name']); ?>"></span>
                    <?php endif; ?>
                </div>
                <div class="colour-fields">
                    <div class="colour-line">
                        <input type="text" name="name" value="<?php echo store_e($c['name']); ?>" maxlength="80" required aria-label="Colour name">
                        <label class="colour-pick" title="Body colour"><input type="color" name="hex" value="<?php echo store_e(strtolower($c['hex'])); ?>"></label>
                        <label class="checkbox-inline"><input type="checkbox" name="two_tone" value="1" <?php echo $c['hex2'] ? 'checked' : ''; ?> data-two-tone> Two-tone</label>
                        <label class="colour-pick" title="Roof colour" data-roof <?php echo $c['hex2'] ? '' : 'hidden'; ?>><input type="color" name="hex2" value="<?php echo store_e(strtolower($c['hex2'] ?: '#1e1e1e')); ?>"></label>
                        <input type="number" name="sort_order" value="<?php echo (int)($sortOrders[$c['color_id']] ?? 0); ?>" class="order-input" aria-label="Order" title="Order">
                    </div>
                    <div class="colour-line">
                        <label class="file-inline"><?php echo store_icon('plus', 14); ?> <?php echo $c['image_url'] ? 'Replace photo' : 'Add photo'; ?><input type="file" name="photo_<?php echo (int)$c['color_id']; ?>" accept="image/jpeg,image/png,image/webp"></label>
                        <?php if ($c['image_url']): ?>
                            <label class="checkbox-inline"><input type="checkbox" name="remove_photo" value="1"> Remove photo</label>
                        <?php endif; ?>
                        <span class="colour-actions">
                            <button class="btn btn-secondary btn-sm" type="submit">Save</button>
                            <button class="btn btn-danger btn-sm" type="submit" form="del-<?php echo $fid; ?>" aria-label="Delete colour"><?php echo store_icon('trash', 14); ?></button>
                        </span>
                    </div>
                </div>
            </form>
            <form method="post" id="del-<?php echo $fid; ?>" data-confirm="Delete this colour?">
                <input type="hidden" name="action" value="delete_color"><input type="hidden" name="anchor" value="sec-colours">
                <input type="hidden" name="color_id" value="<?php echo (int)$c['color_id']; ?>">
            </form>
        <?php endforeach; ?>
    </div>

    <form method="post" enctype="multipart/form-data" class="colour-row colour-new">
        <input type="hidden" name="action" value="add_color"><input type="hidden" name="anchor" value="sec-colours">
        <div class="colour-preview colour-preview-empty"><?php echo store_icon('plus', 26); ?></div>
        <div class="colour-fields">
            <div class="colour-line">
                <input type="text" name="name" placeholder="New colour, e.g. Super White" maxlength="80" required aria-label="New colour name">
                <label class="colour-pick" title="Body colour"><input type="color" name="hex" value="#ffffff"></label>
                <label class="checkbox-inline"><input type="checkbox" name="two_tone" value="1" data-two-tone> Two-tone</label>
                <label class="colour-pick" title="Roof colour" data-roof hidden><input type="color" name="hex2" value="#1e1e1e"></label>
            </div>
            <div class="colour-line">
                <label class="file-inline"><?php echo store_icon('plus', 14); ?> Photo (optional)<input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label>
                <span class="colour-actions"><button class="btn btn-primary btn-sm" type="submit"><?php echo store_icon('plus', 14); ?> Add colour</button></span>
            </div>
        </div>
    </form>
</section>


<section class="card" id="sec-interior" data-panel="photos">
    <h2>Interior</h2>
    <p class="muted small" style="margin-top:-0.5rem;">One photo per interior option (e.g. Black fabric, Tan leather, GR Sport). Customers switch between them in the Interior section of the model page. Landscape photos of the dashboard work best. With no interiors, the section is hidden.</p>

    <?php if (empty($interiors)): ?>
        <p class="muted">No interiors yet. Add the first one below.</p>
    <?php endif; ?>

    <div class="colour-list">
        <?php foreach ($interiors as $in): $iid = (int)$in['interior_id']; ?>
            <form method="post" enctype="multipart/form-data" class="colour-row" id="int<?php echo $iid; ?>">
                <input type="hidden" name="action" value="update_interior">
                <input type="hidden" name="interior_id" value="<?php echo $iid; ?>">
                <input type="hidden" name="anchor" value="sec-interior">
                <div class="colour-preview interior-preview"><img src="<?php echo store_e(store_img_src($in['image_url'])); ?>" alt=""></div>
                <div class="colour-fields">
                    <div class="colour-line">
                        <input type="text" name="name" value="<?php echo store_e($in['name']); ?>" maxlength="80" required aria-label="Interior name">
                        <input type="number" name="sort_order" value="<?php echo (int)$in['sort_order']; ?>" class="order-input" aria-label="Order" title="Order">
                    </div>
                    <div class="colour-line">
                        <label class="file-inline"><?php echo store_icon('image', 14); ?> Replace photo<input type="file" name="photo_<?php echo $iid; ?>" accept="image/jpeg,image/png,image/webp"></label>
                        <span class="colour-actions">
                            <button class="btn btn-secondary btn-sm" type="submit">Save</button>
                            <button class="btn btn-danger btn-sm" type="submit" form="del-int<?php echo $iid; ?>" aria-label="Delete interior"><?php echo store_icon('trash', 14); ?></button>
                        </span>
                    </div>
                </div>
            </form>
            <form method="post" id="del-int<?php echo $iid; ?>" data-confirm="Delete this interior and its photo?">
                <input type="hidden" name="action" value="delete_interior">
                <input type="hidden" name="interior_id" value="<?php echo $iid; ?>">
                <input type="hidden" name="anchor" value="sec-interior">
            </form>
        <?php endforeach; ?>
    </div>

    <form method="post" enctype="multipart/form-data" class="colour-row colour-new">
        <input type="hidden" name="action" value="add_interior">
        <input type="hidden" name="anchor" value="sec-interior">
        <div class="colour-preview interior-preview colour-preview-empty"><?php echo store_icon('plus', 26); ?></div>
        <div class="colour-fields">
            <div class="colour-line">
                <input type="text" name="name" placeholder="New interior, e.g. Black leather" maxlength="80" required aria-label="New interior name">
            </div>
            <div class="colour-line">
                <label class="file-inline"><?php echo store_icon('image', 14); ?> Photo<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label>
                <span class="colour-actions"><button class="btn btn-primary btn-sm" type="submit"><?php echo store_icon('plus', 14); ?> Add interior</button></span>
            </div>
        </div>
    </form>
</section>

<section class="card" id="sec-gallery" data-panel="photos">
    <h2>Gallery</h2>
    <p class="muted small" style="margin-top:-0.5rem;">Photos customers can scroll through: exterior, interior, details. Use your own photos.</p>
    <form method="post" enctype="multipart/form-data" class="colour-line" style="margin-bottom:1rem;">
        <input type="hidden" name="action" value="add_photos">
        <input type="hidden" name="anchor" value="sec-gallery">
        <label class="file-inline"><?php echo store_icon('image', 14); ?> Choose photos<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required></label>
        <button class="btn btn-primary btn-sm" type="submit"><?php echo store_icon('plus', 14); ?> Add to gallery</button>
    </form>
    <?php if (empty($gallery)): ?>
        <p class="muted">No photos yet — the gallery section is hidden on the shop until you add some.</p>
    <?php else: ?>
        <div class="gallery-admin">
            <?php foreach ($gallery as $g): ?>
                <div class="gallery-admin-item">
                    <img src="<?php echo store_e(store_img_src($g['image_url'])); ?>" alt="">
                    <form method="post" class="gallery-admin-fields">
                        <input type="hidden" name="action" value="update_photo">
                        <input type="hidden" name="anchor" value="sec-gallery">
                        <input type="hidden" name="photo_id" value="<?php echo (int)$g['photo_id']; ?>">
                        <input type="text" name="caption" value="<?php echo store_e($g['caption']); ?>" placeholder="Caption (optional)" maxlength="160">
                        <div class="colour-line">
                            <input type="number" name="sort_order" value="<?php echo (int)($photoOrders[$g['photo_id']] ?? 0); ?>" class="order-input" title="Order" aria-label="Order">
                            <button class="btn btn-secondary btn-sm" type="submit">Save</button>
                            <button class="btn btn-danger btn-sm" type="submit" form="delp-<?php echo (int)$g['photo_id']; ?>" aria-label="Delete photo"><?php echo store_icon('trash', 14); ?></button>
                        </div>
                    </form>
                    <form method="post" id="delp-<?php echo (int)$g['photo_id']; ?>" data-confirm="Delete this photo?">
                        <input type="hidden" name="action" value="delete_photo">
                        <input type="hidden" name="anchor" value="sec-gallery">
                        <input type="hidden" name="photo_id" value="<?php echo (int)$g['photo_id']; ?>">
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<section class="card" id="sec-versions" data-panel="versions">
    <h2>Versions</h2>
    <p class="muted small" style="margin-top:-0.5rem;">Each version gets its own card with a photo, optional starting price, a downloadable datasheet (PDF) and specifications. Type specs one per line as <strong>Label: Value</strong>, e.g. <em>Fuel type: Petrol</em>. Empty groups are hidden.</p>

    <?php
    $versionForm = function (?array $v) use ($tall, $colors, $modelId, $model) {
        $isNew = $v === null;
        $vid = $isNew ? 0 : (int)$v['version_id'];
        ?>
        <details class="ver-fold<?php echo $isNew ? ' is-new' : ''; ?>"<?php echo $isNew ? '' : ' id="v' . $vid . '"'; ?>>
            <summary>
                <?php if ($isNew): ?>
                    <span class="ver-fold-name"><?php echo store_icon('plus', 16); ?> Add a version</span>
                <?php else: $n = 0; foreach ($v['specs'] as $rows) $n += count($rows); ?>
                    <span class="ver-fold-name"><?php echo store_e($v['name']); ?></span>
                    <span class="ver-fold-meta"><?php echo $v['price_from'] ? 'From ' . store_price($v['price_from']) . ' · ' : ''; ?><?php echo $n; ?> specs<?php echo $v['datasheet_url'] ? ' · PDF' : ''; ?></span>
                <?php endif; ?>
                <span class="ver-fold-chev" aria-hidden="true"><?php echo store_icon('chevron', 16); ?></span>
            </summary>
        <form method="post" enctype="multipart/form-data" class="version-admin<?php echo $isNew ? ' is-new' : ''; ?>">
            <input type="hidden" name="action" value="<?php echo $isNew ? 'add_version' : 'update_version'; ?>">
            <input type="hidden" name="anchor" value="<?php echo $isNew ? 'sec-versions' : 'v' . $vid; ?>">
            <?php if (!$isNew): ?><input type="hidden" name="version_id" value="<?php echo $vid; ?>"><?php endif; ?>
            <div class="version-admin-head">
                <div class="version-admin-img">
                    <?php if (!$isNew && $v['image_url']): ?>
                        <img src="<?php echo store_e(store_img_src($v['image_url'])); ?>" alt="">
                    <?php elseif (!$isNew && ($vPhoto = store_model_photos(store_db())[$modelId] ?? $model['hero_image'])): ?>
                        <img src="<?php echo store_e(store_img_src($vPhoto)); ?>" alt="">
                    <?php elseif (!$isNew): ?>
                        <?php echo store_icon('car', 26); ?>
                    <?php else: ?>
                        <?php echo store_icon('plus', 26); ?>
                    <?php endif; ?>
                </div>
                <div class="version-admin-main">
                    <div class="form-row">
                        <div class="form-group">
                            <label>Version name *</label>
                            <input type="text" name="name" value="<?php echo store_e($v['name'] ?? ''); ?>" maxlength="150" required placeholder="e.g. 1.0 Petrol Style AMT (Automatic)">
                        </div>
                        <div class="form-group">
                            <label>Price from (₵, optional)</label>
                            <input type="number" name="price_from" min="0" step="0.01" value="<?php echo store_e($v['price_from'] ?? ''); ?>">
                        </div>
                    </div>
                    <div class="colour-line">
                        <label class="file-inline"><?php echo store_icon('image', 14); ?> <?php echo !$isNew && $v['image_url'] ? 'Replace photo' : 'Photo'; ?><input type="file" name="<?php echo $isNew ? 'version_image' : 'version_image_' . $vid; ?>" accept="image/jpeg,image/png,image/webp"></label>
                        <?php if (!$isNew && $v['image_url']): ?><label class="checkbox-inline"><input type="checkbox" name="remove_image" value="1"> Remove photo</label><?php endif; ?>
                        <label class="file-inline"><?php echo store_icon('download', 14); ?> <?php echo !$isNew && $v['datasheet_url'] ? 'Replace datasheet' : 'Datasheet (PDF)'; ?><input type="file" name="<?php echo $isNew ? 'datasheet' : 'datasheet_' . $vid; ?>" accept="application/pdf"></label>
                        <?php if (!$isNew && $v['datasheet_url']): ?>
                            <a class="small" href="<?php echo store_e(store_img_src($v['datasheet_url'])); ?>" target="_blank">View PDF</a>
                            <label class="checkbox-inline"><input type="checkbox" name="remove_datasheet" value="1"> Remove</label>
                        <?php endif; ?>
                        <?php if (!$isNew): ?><input type="number" name="sort_order" value="<?php echo (int)$v['sort_order']; ?>" class="order-input" title="Order" aria-label="Order"><?php endif; ?>
                    </div>
                </div>
            </div>
            <details class="version-admin-specs" open>
                <summary>Specifications <span class="muted small">(<?php
                    $n = 0; if (!$isNew) foreach ($v['specs'] as $rows) $n += count($rows); echo $n; ?> filled in)</span></summary>
                <div class="spec-edit-grid">
                    <?php foreach (STORE_SPEC_GROUPS as $g => [$label, $icon]):
                        $lines = '';
                        if (!$isNew) foreach ($v['specs'][$g] as [$k, $val]) $lines .= $k . ': ' . $val . "\n"; ?>
                        <div class="form-group">
                            <label><?php echo store_icon($icon, 14); ?> <?php echo store_e($label); ?></label>
                            <textarea name="spec_<?php echo $g; ?>" rows="4" placeholder="<?php echo $g === 'engine' ? "Fuel type: Petrol\nDisplacement (cc): 998" : 'Label: Value'; ?>"><?php echo store_e(rtrim($lines)); ?></textarea>
                        </div>
                    <?php endforeach; ?>
                </div>
            </details>
            <div class="version-admin-foot">
                <?php if ($isNew): ?>
                    <button class="btn btn-primary btn-sm" type="submit"><?php echo store_icon('plus', 14); ?> Add version</button>
                <?php else: ?>
                    <button class="btn btn-danger btn-sm" type="submit" form="delv-<?php echo $vid; ?>"><?php echo store_icon('trash', 14); ?> Delete</button>
                    <button class="btn btn-primary btn-sm" type="submit">Save version</button>
                <?php endif; ?>
            </div>
        </form>
        <?php if (!$isNew): ?>
            <form method="post" id="delv-<?php echo $vid; ?>" data-confirm="Delete this version?">
                <input type="hidden" name="action" value="delete_version">
                <input type="hidden" name="anchor" value="sec-versions">
                <input type="hidden" name="version_id" value="<?php echo $vid; ?>">
            </form>
        <?php endif; ?>
        </details>
        <?php
    };
    foreach ($versions as $v) $versionForm($v);
    ?>
    <?php $versionForm(null); ?>
</section>

<script>
// Tabs: show one group of sections at a time. After saving, the page returns to the section it came from.
(function () {
    var nav = document.querySelector('[data-model-tabs]');
    if (!nav) return;
    var panels = document.querySelectorAll('[data-panel]');
    function show(tab) {
        panels.forEach(function (p) { p.hidden = p.dataset.panel !== tab; });
        nav.querySelectorAll('a').forEach(function (a) { var on = a.dataset.tab === tab; a.classList.toggle('is-active', on); if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current'); });
    }
    function fromHash() {
        var h = location.hash.slice(1);
        if (['overview', 'versions', 'colours', 'photos'].indexOf(h) !== -1) return show(h);
        var el = h && document.getElementById(h);
        if (el) {
            var panel = el.closest('[data-panel]'); show(panel ? panel.dataset.panel : 'overview');
            if (el.tagName === 'DETAILS') el.open = true;
            setTimeout(function () { el.scrollIntoView({ block: 'start' }); }, 0);
            return;
        }
        show('overview');
    }
    nav.addEventListener('click', function (e) {
        var a = e.target.closest('a[data-tab]'); if (!a) return;
        e.preventDefault(); history.replaceState(null, '', '#' + a.dataset.tab); show(a.dataset.tab);
    });
    window.addEventListener('hashchange', fromHash);
    fromHash();
})();
document.querySelectorAll('[data-two-tone]').forEach(function (box) {
    box.addEventListener('change', function () {
        var roof = box.closest('.colour-line').querySelector('[data-roof]');
        if (roof) roof.hidden = !box.checked;
    });
});
document.querySelectorAll('.file-inline input').forEach(function (input) {
    input.addEventListener('change', function () {
        if (input.files[0]) input.parentElement.firstChild.nextSibling.textContent = ' ' + input.files[0].name;
    });
});
</script>

<?php admin_footer(); ?>
