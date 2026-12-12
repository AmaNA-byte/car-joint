<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Brands and their models (product lines): Toyota → Corolla, Camry, Land Cruiser…
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

function unique_slug(PDO $db, string $table, string $name, array $scope = [], int $exceptId = 0): string {
    $base = store_slugify($name);
    $idCol = $table === 'car_brands' ? 'brand_id' : 'model_id';
    for ($i = 1; $i < 100; $i++) {
        $slug = $i === 1 ? $base : $base . '-' . $i;
        $sql = "SELECT COUNT(*) FROM {$table} WHERE slug = :s AND {$idCol} <> :id";
        $params = [':s' => $slug, ':id' => $exceptId];
        foreach ($scope as $col => $val) { $sql .= " AND {$col} = :{$col}"; $params[":{$col}"] = $val; }
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        if ((int)$stmt->fetchColumn() === 0) return $slug;
    }
    return $base . '-' . bin2hex(random_bytes(3));
}

$notice = '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $name = trim($_POST['name'] ?? '');
    $body = $_POST['body_type'] ?? '';
    $body = isset(STORE_BODY_TYPES[$body]) ? $body : null;

    try {
        switch ($action) {
            case 'add_brand':
                if ($name === '') { $errors[] = 'Enter a brand name.'; break; }
                $stmt = $db->prepare("INSERT INTO car_brands (name, slug) VALUES (:n, :s)");
                $stmt->execute([':n' => $name, ':s' => unique_slug($db, 'car_brands', $name)]);
                $notice = "Brand “{$name}” added. Now add its models.";
                break;

            case 'rename_brand':
                $id = (int)$_POST['brand_id'];
                if ($name === '') { $errors[] = 'Brand name can’t be empty.'; break; }
                $db->beginTransaction();
                $db->prepare("UPDATE car_brands SET name = :n, slug = :s WHERE brand_id = :id")
                   ->execute([':n' => $name, ':s' => unique_slug($db, 'car_brands', $name, [], $id), ':id' => $id]);
                // Keep the car names in sync
                $db->prepare("UPDATE cars c JOIN car_models m ON m.model_id = c.model_id SET c.brand = :n WHERE m.brand_id = :id")
                   ->execute([':n' => $name, ':id' => $id]);
                $db->commit();
                $notice = 'Brand renamed.';
                break;

            case 'delete_brand':
                // Interiors have no cascade link, so remove them first (other model data cascades)
                $db->prepare("DELETE i FROM model_interiors i JOIN car_models m ON m.model_id = i.model_id WHERE m.brand_id = :id")->execute([':id' => (int)$_POST['brand_id']]);
                $db->prepare("DELETE FROM car_brands WHERE brand_id = :id")->execute([':id' => (int)$_POST['brand_id']]);
                $notice = 'Brand deleted. Any cars that used it keep their name but are no longer linked to a model.';
                break;

            case 'add_model':
                $brandId = (int)$_POST['brand_id'];
                if ($name === '') { $errors[] = 'Enter a model name.'; break; }
                $stmt = $db->prepare("INSERT INTO car_models (brand_id, name, slug, body_type) VALUES (:b, :n, :s, :bt)");
                $stmt->execute([':b' => $brandId, ':n' => $name, ':s' => unique_slug($db, 'car_models', $name, ['brand_id' => $brandId]), ':bt' => $body]);
                $notice = "Model “{$name}” added.";
                break;

            case 'update_model':
                $id = (int)$_POST['model_id'];
                if ($name === '') { $errors[] = 'Model name can’t be empty.'; break; }
                $brandId = (int)$db->query("SELECT brand_id FROM car_models WHERE model_id = " . $id)->fetchColumn();
                $db->beginTransaction();
                $db->prepare("UPDATE car_models SET name = :n, slug = :s, body_type = :bt WHERE model_id = :id")
                   ->execute([':n' => $name, ':s' => unique_slug($db, 'car_models', $name, ['brand_id' => $brandId], $id), ':bt' => $body, ':id' => $id]);
                $db->prepare("UPDATE cars SET model = :n WHERE model_id = :id")->execute([':n' => $name, ':id' => $id]);
                $db->commit();
                $notice = 'Model saved.';
                break;

            case 'delete_model':
                $db->prepare("DELETE FROM model_interiors WHERE model_id = :id")->execute([':id' => (int)$_POST['model_id']]);
                $db->prepare("DELETE FROM car_models WHERE model_id = :id")->execute([':id' => (int)$_POST['model_id']]);
                $notice = 'Model deleted. Any cars that used it keep their name but are no longer linked.';
                break;
        }
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        $errors[] = $e->getCode() === '23000' ? 'That name already exists.' : 'Could not save: ' . $e->getMessage();
    }

    if (empty($errors)) {
        $_SESSION['brands_notice'] = $notice;
        header('Location: brands.php' . (!empty($_POST['brand_id']) ? '#brand-' . (int)$_POST['brand_id'] : ''));
        exit;
    }
}

if (!empty($_SESSION['brands_notice'])) {
    $notice = $_SESSION['brands_notice'];
    unset($_SESSION['brands_notice']);
}

// Brands with models and car counts (all cars, and cars for sale)
$rows = $db->query("
    SELECT b.brand_id, b.name AS brand, m.model_id, m.name AS model, m.body_type,
           COUNT(c.car_id) AS cars_total,
           SUM(c.status = 'available') AS cars_for_sale
    FROM car_brands b
    LEFT JOIN car_models m ON m.brand_id = b.brand_id
    LEFT JOIN cars c ON c.model_id = m.model_id AND c.status <> 'removed'
    GROUP BY b.brand_id, m.model_id
    ORDER BY b.sort_order = 0, b.sort_order, b.name, m.sort_order = 0, m.sort_order, m.name
")->fetchAll(PDO::FETCH_ASSOC);
$brands = [];
foreach ($rows as $r) {
    $bid = (int)$r['brand_id'];
    $brands[$bid] = $brands[$bid] ?? ['name' => $r['brand'], 'models' => [], 'cars' => 0];
    if ($r['model_id'] !== null) {
        $brands[$bid]['models'][] = $r;
        $brands[$bid]['cars'] += (int)$r['cars_total'];
    }
}

// Catalogue readiness per model: versions with specs, colours, 3D model, photo, brand/model slugs
$ready = [];
foreach ($db->query("SELECT m.model_id, m.slug, b.slug AS brand_slug,
                            (SELECT COUNT(*) FROM model_versions v WHERE v.model_id = m.model_id) AS versions,
                            (SELECT COUNT(*) FROM model_versions v WHERE v.model_id = m.model_id AND v.specs IS NOT NULL AND v.specs <> '') AS specs,
                            (SELECT COUNT(*) FROM model_colors mc WHERE mc.model_id = m.model_id) AS colours,
                            (SELECT COUNT(*) FROM showroom_models s WHERE s.model_id = m.model_id AND s.glb_url IS NOT NULL AND s.glb_url <> '') AS has_3d
                     FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id") as $r) {
    $ready[(int)$r['model_id']] = $r;
}
$photos = store_model_photos($db);
$openRequests = (int)$db->query("SELECT COUNT(*) FROM catalogue_requests WHERE status = 'sent'")->fetchColumn();

admin_header('Brands & models', 'brands');
?>

<div class="page-head">
    <div>
        <h1 class="page-title">Brands &amp; models</h1>
        <p class="page-subtitle">Every car you can list. Each model comes ready with its specifications, colours, photos and 3D model, so adding a car takes a few clicks.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-secondary" href="request-model.php"><?php echo store_icon('spark', 16); ?> Request a new model<?php echo $openRequests ? ' <span class="nav-badge">' . $openRequests . '</span>' : ''; ?></a>
        <a class="btn btn-primary" href="add-car.php"><?php echo store_icon('plus', 16); ?> Add a car</a>
    </div>
</div>

<?php if ($notice): ?><div class="alert alert-success"><?php echo store_e($notice); ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

<?php foreach ($brands as $bid => $b): if (!$b['models']) continue;
    $forSale = array_sum(array_map(fn($m) => (int)$m['cars_for_sale'], $b['models'])); ?>
    <section class="cat-brand">
        <h2><?php echo store_e($b['name']); ?> <small><?php echo count($b['models']); ?> <?php echo count($b['models']) === 1 ? 'model' : 'models'; ?> · <?php echo $forSale; ?> for sale</small></h2>
        <div class="cat-grid">
            <?php foreach ($b['models'] as $m): $mid = (int)$m['model_id']; $r = $ready[$mid] ?? []; ?>
                <article class="cat-card">
                    <a class="cat-img" href="model.php?id=<?php echo $mid; ?>" title="Details &amp; colours">
                        <?php if (!empty($photos[$mid])): ?><img src="<?php echo store_e(store_url($photos[$mid])); ?>" alt="" loading="lazy"><?php else: ?><span class="no-photo"><?php echo store_icon('car', 30); ?></span><?php endif; ?>
                    </a>
                    <div class="cat-body">
                        <h3><?php echo store_e($m['model']); ?></h3>
                        <p class="muted small"><?php echo (int)($r['versions'] ?? 0); ?> <?php echo (int)($r['versions'] ?? 0) === 1 ? 'version' : 'versions'; ?> · <?php echo (int)$m['cars_for_sale']; ?> for sale</p>
                        <ul class="cat-ready">
                            <li class="<?php echo !empty($r['specs']) ? 'ok' : 'no'; ?>"><?php echo store_icon(!empty($r['specs']) ? 'check' : 'close', 12); ?> Specs</li>
                            <li class="<?php echo !empty($r['colours']) ? 'ok' : 'no'; ?>"><?php echo store_icon(!empty($r['colours']) ? 'check' : 'close', 12); ?> Colours</li>
                            <li class="<?php echo !empty($r['has_3d']) ? 'ok' : 'no'; ?>"><?php echo store_icon(!empty($r['has_3d']) ? 'check' : 'close', 12); ?> 3D</li>
                        </ul>
                        <div class="cat-actions">
                            <a class="btn btn-primary btn-sm" href="add-car.php?model=<?php echo $mid; ?>"><?php echo store_icon('plus', 14); ?> Add a car</a>
                            <?php if (!empty($r['slug'])): ?><a class="btn btn-secondary btn-sm" href="../cars.php?brand=<?php echo store_e(urlencode($r['brand_slug'])); ?>&amp;model=<?php echo store_e(urlencode($r['slug'])); ?>" target="_blank">View</a><?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>

<?php if (empty($brands)): ?>
    <?php store_empty('car', 'No models yet', 'Request your first model and we will set it up for you.', 'admin/request-model.php', 'Request a new model'); ?>
<?php endif; ?>

<details class="card cat-manage"<?php echo $errors ? ' open' : ''; ?>>
    <summary><?php echo store_icon('gear', 16); ?> Manage catalogue <small class="muted">(website team: add, rename or remove brands and models)</small></summary>

<form method="post" class="card brand-add">
    <input type="hidden" name="action" value="add_brand">
    <label for="new-brand" style="margin:0;">Add a brand</label>
    <input id="new-brand" type="text" name="name" placeholder="e.g. Lexus" required maxlength="80">
    <button class="btn btn-primary" type="submit"><?php echo store_icon('plus', 16); ?> Add brand</button>
</form>

<?php if (empty($brands)): ?>
    <?php store_empty('car', 'No brands yet', 'Add your first brand above, then add its models.'); ?>
<?php endif; ?>

<?php foreach ($brands as $bid => $b): ?>
    <section class="card brand-card" id="brand-<?php echo $bid; ?>">
        <div class="brand-card-head">
            <form method="post" class="inline-form">
                <input type="hidden" name="action" value="rename_brand">
                <input type="hidden" name="brand_id" value="<?php echo $bid; ?>">
                <input type="text" name="name" value="<?php echo store_e($b['name']); ?>" class="brand-name-input" aria-label="Brand name" maxlength="80" required>
                <button class="btn btn-secondary btn-sm" type="submit">Rename</button>
            </form>
            <span class="muted small"><?php echo count($b['models']); ?> <?php echo count($b['models']) === 1 ? 'model' : 'models'; ?> · <?php echo $b['cars']; ?> <?php echo $b['cars'] === 1 ? 'car' : 'cars'; ?></span>
            <form method="post" data-confirm="<?php echo store_e('Delete ' . $b['name'] . ' and all its models?' . ($b['cars'] ? "\n\n" . $b['cars'] . ' car(s) will keep their name but lose the link.' : '')); ?>">
                <input type="hidden" name="action" value="delete_brand">
                <input type="hidden" name="brand_id" value="<?php echo $bid; ?>">
                <button class="btn btn-danger btn-sm" type="submit"><?php echo store_icon('trash', 14); ?> Delete brand</button>
            </form>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                <tr><th>Model</th><th>Usual body type</th><th>Cars</th><th style="text-align:right;">Actions</th></tr>
                </thead>
                <tbody>
                <?php foreach ($b['models'] as $m): $fid = 'm' . (int)$m['model_id']; ?>
                    <tr>
                        <td>
                            <input form="<?php echo $fid; ?>" type="text" name="name" value="<?php echo store_e($m['model']); ?>" maxlength="100" required aria-label="Model name">
                        </td>
                        <td>
                            <select form="<?php echo $fid; ?>" name="body_type" aria-label="Body type">
                                <option value="">—</option>
                                <?php echo admin_options(STORE_BODY_TYPES, (string)$m['body_type']); ?>
                            </select>
                        </td>
                        <td class="small">
                            <a href="cars.php?q=<?php echo store_e(urlencode($m['model'])); ?>"><?php echo (int)$m['cars_total']; ?> total</a>
                            <span class="muted">· <?php echo (int)$m['cars_for_sale']; ?> for sale</span>
                        </td>
                        <td>
                            <div class="row-actions">
                                <form id="<?php echo $fid; ?>" method="post">
                                    <input type="hidden" name="action" value="update_model">
                                    <input type="hidden" name="model_id" value="<?php echo (int)$m['model_id']; ?>">
                                    <input type="hidden" name="brand_id" value="<?php echo $bid; ?>">
                                    <button class="btn btn-secondary btn-sm" type="submit">Save</button>
                                </form>
                                <a class="btn btn-secondary btn-sm" href="model.php?id=<?php echo (int)$m['model_id']; ?>"><?php echo store_icon('spark', 14); ?> Details &amp; colours</a>
                                <a class="btn btn-secondary btn-sm" href="add-car.php?model=<?php echo (int)$m['model_id']; ?>"><?php echo store_icon('plus', 14); ?> Add car</a>
                                <form method="post" data-confirm="<?php echo store_e('Delete the ' . $m['model'] . ' model?'); ?>">
                                    <input type="hidden" name="action" value="delete_model">
                                    <input type="hidden" name="model_id" value="<?php echo (int)$m['model_id']; ?>">
                                    <input type="hidden" name="brand_id" value="<?php echo $bid; ?>">
                                    <button class="btn btn-danger btn-sm" type="submit" aria-label="Delete model"><?php echo store_icon('trash', 14); ?></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <tr class="add-row">
                    <td><input form="add-<?php echo $bid; ?>" type="text" name="name" placeholder="New model, e.g. Corolla Cross" maxlength="100" required aria-label="New model name"></td>
                    <td>
                        <select form="add-<?php echo $bid; ?>" name="body_type" aria-label="Body type">
                            <option value="">—</option>
                            <?php echo admin_options(STORE_BODY_TYPES, ''); ?>
                        </select>
                    </td>
                    <td></td>
                    <td>
                        <form id="add-<?php echo $bid; ?>" method="post" class="row-actions">
                            <input type="hidden" name="action" value="add_model">
                            <input type="hidden" name="brand_id" value="<?php echo $bid; ?>">
                            <button class="btn btn-primary btn-sm" type="submit"><?php echo store_icon('plus', 14); ?> Add model</button>
                        </form>
                    </td>
                </tr>
                </tbody>
            </table>
        </div>
    </section>
<?php endforeach; ?>
</details>

<?php admin_footer(); ?>
