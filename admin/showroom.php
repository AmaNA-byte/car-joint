<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// 3D showroom settings: extra option prices (rims, upholstery, trim) and an optional real 3D file per model.
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/showroom.php';

const SR_FINISHES = ['metal' => 'Metallic', 'gloss' => 'Gloss', 'matte' => 'Matte'];
const SR_MAX_GLB_MB = 40;

$notice = '';
$errors = [];
showroom_ensure_tables($db);

function sr_hex(string $v): string {
    return preg_match('/^#[0-9a-f]{6}$/i', $v) ? strtoupper($v) : '#888888';
}

function sr_delete_file(?string $path): void {
    if (!$path || strpos($path, 'uploads/showroom/') !== 0) return;
    $file = realpath(__DIR__ . '/../' . $path);
    $dir  = realpath(__DIR__ . '/../uploads/showroom');
    if ($file && $dir && strpos($file, $dir) === 0 && is_file($file)) @unlink($file);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        switch ($action) {
            case 'save_options':
                $stmt = $db->prepare("UPDATE showroom_options SET name = :n, hex = :h, finish = :f, price = :p, sort_order = :o WHERE option_id = :id");
                foreach ((array)($_POST['opt'] ?? []) as $id => $o) {
                    $name = trim((string)($o['name'] ?? ''));
                    if ($name === '') continue;
                    $finish = isset(SR_FINISHES[$o['finish'] ?? '']) ? $o['finish'] : 'metal';
                    $stmt->execute([':n' => mb_substr($name, 0, 80), ':h' => sr_hex((string)($o['hex'] ?? '')), ':f' => $finish,
                                    ':p' => max(0, (float)($o['price'] ?? 0)), ':o' => (int)($o['sort'] ?? 0), ':id' => (int)$id]);
                }
                $notice = 'Options saved.';
                break;

            case 'add_option':
                $grp = $_POST['grp'] ?? '';
                $name = trim($_POST['name'] ?? '');
                if (!isset(SHOWROOM_GROUPS[$grp])) { $errors[] = 'Choose a valid option group.'; break; }
                if ($name === '') { $errors[] = 'Enter a name for the new option.'; break; }
                $finish = isset(SR_FINISHES[$_POST['finish'] ?? '']) ? $_POST['finish'] : 'metal';
                $next = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM showroom_options")->fetchColumn();
                $db->prepare("INSERT INTO showroom_options (grp, name, hex, finish, price, sort_order) VALUES (?, ?, ?, ?, ?, ?)")
                   ->execute([$grp, mb_substr($name, 0, 80), sr_hex($_POST['hex'] ?? ''), $finish, max(0, (float)($_POST['price'] ?? 0)), $next]);
                $notice = "“{$name}” added.";
                break;

            case 'delete_option':
                $id = (int)($_POST['option_id'] ?? 0);
                $row = $db->query("SELECT grp, (SELECT COUNT(*) FROM showroom_options x WHERE x.grp = o.grp) n FROM showroom_options o WHERE option_id = {$id}")->fetch(PDO::FETCH_ASSOC);
                if ($row && (int)$row['n'] <= 1) { $errors[] = 'Each group needs at least one option. Add another one before deleting this.'; break; }
                $db->prepare("DELETE FROM showroom_options WHERE option_id = ?")->execute([$id]);
                $notice = 'Option deleted.';
                break;

            case 'save_model':
                $mid = (int)($_POST['model_id'] ?? 0);
                $shape = $_POST['shape'] ?? '';
                $shape = isset(SHOWROOM_SHAPES[$shape]) ? $shape : null;
                $current = showroom_model_settings($db, $mid);
                $glb = $current['glb_url'] ?? null;

                if (!empty($_POST['remove_glb'])) { sr_delete_file($glb); $glb = null; }

                $f = $_FILES['glb'] ?? null;
                if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) { $errors[] = 'That 3D file is too big for the server’s upload limit. Use a file under ' . SR_MAX_GLB_MB . 'MB.'; break; }
                    if ($f['error'] !== UPLOAD_ERR_OK) { $errors[] = 'The 3D file could not be uploaded. Please try again.'; break; }
                    if (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'glb') { $errors[] = 'The 3D file must be a .glb file.'; break; }
                    if ($f['size'] > SR_MAX_GLB_MB * 1024 * 1024) { $errors[] = 'Use a 3D file under ' . SR_MAX_GLB_MB . 'MB so it loads on phones.'; break; }
                    $magic = file_get_contents($f['tmp_name'], false, null, 0, 4);
                    if ($magic !== 'glTF') { $errors[] = 'That file is not a valid .glb 3D model.'; break; }
                    $dir = __DIR__ . '/../uploads/showroom';
                    if (!is_dir($dir)) @mkdir($dir, 0775, true);
                    $name = 'model_' . $mid . '_' . bin2hex(random_bytes(6)) . '.glb';
                    if (!@move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
                        $errors[] = 'The server could not save the file. Make sure the uploads/showroom folder can be written to.';
                        break;
                    }
                    sr_delete_file($glb);
                    $glb = 'uploads/showroom/' . $name;
                    // Guess which material is which part; the admin can correct it below
                    $guess = [];
                    foreach (showroom_glb_materials($dir . '/' . $name) as $mat) {
                        $part = showroom_guess_part($mat);
                        if ($part !== '') $guess[$mat] = $part;
                    }
                    $map = json_encode($guess, JSON_UNESCAPED_UNICODE);
                    $uploaded = true;
                }
                if (!$glb) $map = null;
                elseif (!isset($map)) $map = $current['material_map'] ?? null;

                $db->prepare("INSERT INTO showroom_models (model_id, shape, glb_url, material_map) VALUES (:m, :s, :g, :mm)
                              ON DUPLICATE KEY UPDATE shape = VALUES(shape), glb_url = VALUES(glb_url), material_map = VALUES(material_map)")
                   ->execute([':m' => $mid, ':s' => $shape, ':g' => $glb, ':mm' => $map]);
                $notice = !empty($uploaded) ? '3D model uploaded. Check which part each material is, under “Parts of uploaded models”.' : '3D settings saved.';
                break;

            case 'save_materials':
                $mid = (int)($_POST['model_id'] ?? 0);
                $map = [];
                foreach ((array)($_POST['part'] ?? []) as $mat => $part) {
                    if (isset(SHOWROOM_PARTS[$part])) $map[(string)$mat] = $part;
                }
                $db->prepare("UPDATE showroom_models SET material_map = :mm WHERE model_id = :m")
                   ->execute([':mm' => json_encode($map, JSON_UNESCAPED_UNICODE), ':m' => $mid]);
                $notice = 'Parts saved. Open Preview to check the colour options.';
                break;
        }
    } catch (Exception $e) {
        $errors[] = 'Something went wrong: ' . $e->getMessage();
    }
    if (!$errors) {
        $anchor = ($action === 'save_materials' || !empty($uploaded)) ? '#parts-' . $mid : '#model-' . ($mid ?? 0);
    header('Location: showroom.php?saved=' . urlencode($notice) . (isset($mid) ? $anchor : ''));
        exit;
    }
}
if (!$notice && isset($_GET['saved'])) $notice = (string)$_GET['saved'];

$options = showroom_options($db);
$models = $db->query("
    SELECT m.model_id, m.name, m.body_type, b.name AS brand, s.shape, s.glb_url, s.material_map,
           (SELECT COUNT(*) FROM cars c WHERE c.model_id = m.model_id AND c.status = 'available' AND c.approval_status = 'approved') AS for_sale
    FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
    LEFT JOIN showroom_models s ON s.model_id = m.model_id
    ORDER BY b.name, m.name
")->fetchAll(PDO::FETCH_ASSOC);

admin_header('3D showroom', 'showroom');
?>

<div class="page-head">
    <div>
        <h1 class="page-title">3D showroom</h1>
        <p class="page-subtitle">Customers spin each car in 3D and try paint colours and extras. Here you set the extras and their prices; the 3D models are set up for you.</p>
    </div>
    <a class="btn btn-secondary" href="../showroom.php" target="_blank"><?php echo store_icon('car', 16); ?> Open the showroom</a>
</div>

<?php if ($notice): ?><div class="alert alert-success"><?php echo store_icon('check', 18); ?> <?php echo store_e($notice); ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

<h2 class="sr-title">Extras customers can pick</h2>
<p class="muted small" style="margin:-0.4rem 0 1rem;">A price of 0 shows as “Included”. The first one in each list is what customers start with. Paint colours come from each model under <a href="brands.php">Brands &amp; models</a>.</p>
<?php $defaultFinish = ['rims' => 'metal', 'seats' => 'matte', 'trim' => 'metal']; ?>
<form method="post" id="opts"><input type="hidden" name="action" value="save_options"></form>
<div class="sr-groups">
    <?php foreach (SHOWROOM_GROUPS as $g => [$label, $hint]): ?>
        <section class="card sr-group-card">
            <h3><?php echo store_e($label); ?> <small><?php echo store_e($hint); ?></small></h3>
            <?php foreach ($options[$g] as $o): $id = (int)$o['option_id']; ?>
                <div class="sr-opt">
                    <input type="color" name="opt[<?php echo $id; ?>][hex]" value="<?php echo store_e(strtolower($o['hex'])); ?>" form="opts" aria-label="Colour" class="sr-swatch">
                    <input type="text" name="opt[<?php echo $id; ?>][name]" value="<?php echo store_e($o['name']); ?>" maxlength="80" required form="opts" aria-label="Name">
                    <span class="sr-price"><span>₵</span><input type="number" name="opt[<?php echo $id; ?>][price]" value="<?php echo store_e((string)(0 + $o['price'])); ?>" min="0" step="0.01" form="opts" aria-label="Extra price"></span>
                    <input type="hidden" name="opt[<?php echo $id; ?>][finish]" value="<?php echo store_e($o['finish']); ?>" form="opts">
                    <input type="hidden" name="opt[<?php echo $id; ?>][sort]" value="<?php echo (int)$o['sort_order']; ?>" form="opts">
                    <form method="post" data-confirm="Delete <?php echo store_e($o['name']); ?>?"><input type="hidden" name="action" value="delete_option"><input type="hidden" name="option_id" value="<?php echo $id; ?>">
                        <button type="submit" class="sr-del" aria-label="Delete <?php echo store_e($o['name']); ?>" title="Delete"><?php echo store_icon('trash', 14); ?></button></form>
                </div>
            <?php endforeach; ?>
            <form method="post" class="sr-opt sr-opt-add">
                <input type="hidden" name="action" value="add_option"><input type="hidden" name="grp" value="<?php echo $g; ?>"><input type="hidden" name="finish" value="<?php echo $defaultFinish[$g] ?? 'metal'; ?>">
                <input type="color" name="hex" value="#888888" aria-label="Colour" class="sr-swatch">
                <input type="text" name="name" maxlength="80" placeholder="Add <?php echo store_e(strtolower($label)); ?>…" required aria-label="New option name">
                <span class="sr-price"><span>₵</span><input type="number" name="price" min="0" step="0.01" value="0" aria-label="Extra price"></span>
                <button class="sr-add" type="submit" aria-label="Add" title="Add"><?php echo store_icon('plus', 16); ?></button>
            </form>
        </section>
    <?php endforeach; ?>
</div>
<p><button class="btn btn-primary" type="submit" form="opts"><?php echo store_icon('check', 16); ?> Save prices &amp; names</button></p>

<h2 class="sr-title" style="margin-top:2rem;">3D models</h2>
<?php
$partLabels = ['Paint' => 'Paint', 'Rims' => 'Rims', 'Seats' => 'Seats', 'Trim' => 'Trim'];
$modelPhotos = store_model_photos($db);
?>
<div class="sr-models">
    <?php foreach ($models as $m): $mid = (int)$m['model_id'];
        $linked = $m['glb_url'] ? array_values(array_unique(json_decode((string)$m['material_map'], true) ?: [])) : array_keys($partLabels); ?>
        <article class="sr-model">
            <span class="sr-model-img"><?php if (!empty($modelPhotos[$mid])): ?><img src="<?php echo store_e(store_url($modelPhotos[$mid])); ?>" alt="" loading="lazy"><?php endif; ?></span>
            <div class="sr-model-body">
                <strong><?php echo store_e($m['brand'] . ' ' . $m['name']); ?></strong>
                <small class="muted"><?php echo $m['glb_url'] ? 'Real 3D model' : 'Simple 3D shape'; ?></small>
                <ul class="cat-ready">
                    <?php foreach ($partLabels as $k => $lab): $on = in_array($k, $linked, true); ?>
                        <li class="<?php echo $on ? 'ok' : 'no'; ?>"><?php echo store_icon($on ? 'check' : 'close', 11); ?> <?php echo $lab; ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <a class="btn btn-secondary btn-sm" href="../showroom.php?model=<?php echo $mid; ?>" target="_blank">Preview</a>
        </article>
    <?php endforeach; ?>
</div>
<p class="muted small">Ticks show what customers can change on each car. A grey cross means that part can't be recoloured on this 3D model.</p>

<details class="card cat-manage" style="margin-top:1.5rem;"<?php echo isset($_GET['model']) ? ' open' : ''; ?>>
    <summary><?php echo store_icon('gear', 16); ?> 3D setup <small class="muted">(website team: upload 3D files and match their parts)</small></summary>

<section class="card">
    <h2>3D model for each car model</h2>
    <p class="muted small" style="margin-top:-0.4rem;">
        By default each model uses a built-in 3D shape chosen from its body type. If you get a real 3D file of a model (a .glb file, under <?php echo SR_MAX_GLB_MB; ?>MB, with a licence that allows use on a sales website), upload it here.
        After uploading, match its parts under “Parts of uploaded models” so the colour and option buttons work on it.
    </p>
    <div class="table-wrap">
        <table class="sr-admin-table">
            <thead><tr><th>Model</th><th>Built-in shape</th><th>Own 3D file</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($models as $m): $mid = (int)$m['model_id']; $auto = showroom_shape($m['body_type']); ?>
                <tr id="model-<?php echo $mid; ?>">
                    <td><strong><?php echo store_e($m['brand'] . ' ' . $m['name']); ?></strong><br><span class="muted small"><?php echo (int)$m['for_sale']; ?> for sale</span></td>
                    <td>
                        <form method="post" enctype="multipart/form-data" id="mf-<?php echo $mid; ?>">
                            <input type="hidden" name="action" value="save_model"><input type="hidden" name="model_id" value="<?php echo $mid; ?>">
                            <select name="shape">
                                <option value="">Automatic (<?php echo store_e(SHOWROOM_SHAPES[$auto][0]); ?>)</option>
                                <?php foreach (SHOWROOM_SHAPES as $k => [$label]): ?><option value="<?php echo $k; ?>"<?php echo $m['shape'] === $k ? ' selected' : ''; ?>><?php echo store_e($label); ?></option><?php endforeach; ?>
                            </select>
                        </form>
                    </td>
                    <td>
                        <?php if ($m['glb_url']): ?>
                            <span class="badge badge-ok">Uploaded</span>
                            <label class="checkbox-inline small"><input type="checkbox" name="remove_glb" value="1" form="mf-<?php echo $mid; ?>"> Remove</label><br>
                        <?php endif; ?>
                        <input type="file" name="glb" accept=".glb,model/gltf-binary" form="mf-<?php echo $mid; ?>">
                    </td>
                    <td class="sr-admin-actions">
                        <button class="btn btn-primary btn-sm" type="submit" form="mf-<?php echo $mid; ?>">Save</button>
                        <a class="btn btn-secondary btn-sm" href="../showroom.php?model=<?php echo $mid; ?>" target="_blank">Preview</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php $withFiles = array_filter($models, fn($m) => !empty($m['glb_url'])); ?>
<section class="card">
    <h2>Parts of uploaded models</h2>
    <?php if (!$withFiles): ?>
        <p class="muted small" style="margin:0;">When you upload a 3D file for a model above, its parts appear here so you can say which one is the body paint, the rims, the seats and so on. That is what makes the colour and option buttons work on it.</p>
    <?php else: ?>
        <p class="muted small" style="margin-top:-0.4rem;">Every 3D file names its parts differently. Choose what each one is; leave the rest as “Not changeable”. Several materials can be the same part (body paint is often split into a few). Guesses from the names are filled in when you upload.</p>
        <?php foreach ($withFiles as $m):
            $mid = (int)$m['model_id'];
            $mats = showroom_glb_materials(__DIR__ . '/../' . $m['glb_url']);
            $map = json_decode((string)$m['material_map'], true) ?: [];
        ?>
            <form method="post" class="sr-parts" id="parts-<?php echo $mid; ?>">
                <input type="hidden" name="action" value="save_materials"><input type="hidden" name="model_id" value="<?php echo $mid; ?>">
                <h3 class="sr-admin-group"><?php echo store_e($m['brand'] . ' ' . $m['name']); ?> <span class="muted small">· <?php echo count($mats); ?> materials</span></h3>
                <?php if (!$mats): ?>
                    <p class="muted small">This file has no named materials, so colours can't be changed on it. The 3D view still works.</p>
                <?php else: ?>
                    <div class="sr-parts-grid">
                        <?php foreach ($mats as $mat): ?>
                            <label><span><?php echo store_e($mat); ?></span>
                                <select name="part[<?php echo store_e($mat); ?>]">
                                    <option value="">Not changeable</option>
                                    <?php foreach (SHOWROOM_PARTS as $k => $label): ?><option value="<?php echo $k; ?>"<?php echo ($map[$mat] ?? '') === $k ? ' selected' : ''; ?>><?php echo store_e($label); ?></option><?php endforeach; ?>
                                </select>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <button class="btn btn-primary btn-sm" type="submit">Save parts</button>
                    <a class="btn btn-secondary btn-sm" href="../showroom.php?model=<?php echo $mid; ?>" target="_blank">Preview</a>
                <?php endif; ?>
            </form>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
</details>

<style>
.sr-parts { border-top: 1px solid var(--border); padding-top: 0.6rem; margin-top: 0.8rem; }
.sr-parts-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 0.5rem 1rem; margin-bottom: 0.9rem; }
.sr-parts-grid label { display: grid; gap: 0.2rem; font-size: 0.85rem; }
.sr-parts-grid label span { font-family: ui-monospace, Menlo, monospace; font-size: 0.8rem; color: var(--text-2); overflow-wrap: anywhere; }
.sr-admin-group { font-size: 0.95rem; margin: 1.2rem 0 0.5rem; }
.sr-admin-table input[type=text] { min-width: 160px; }
.sr-admin-table input[type=color] { width: 46px; height: 34px; padding: 2px; }
.sr-admin-table td { vertical-align: middle; }
.sr-admin-actions { white-space: nowrap; }
.sr-admin-add { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 0 1rem; align-items: end; }
</style>

<?php admin_footer(); ?>
