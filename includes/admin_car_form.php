<?php
// Car form fields shared by admin/add-car.php and admin/edit-car.php.
// Expects $car (array of current values).
?>
<?php
$tree = store_brand_tree();
$currentModel = (int)($car['model_id'] ?? 0);
$currentBrand = 0;
foreach ($tree as $bid => $b) if (isset($b['models'][$currentModel])) $currentBrand = $bid;
?>
<section class="card">
    <h2>Car details</h2>
    <?php if (empty($tree)): ?>
        <div class="alert alert-info">Add a brand and its models first in <a href="brands.php">Brands &amp; models</a>.</div>
    <?php endif; ?>
    <div class="form-row">
        <div class="form-group">
            <label for="brand_pick">Brand *</label>
            <select id="brand_pick" data-brand-pick required>
                <option value="">Choose a brand</option>
                <?php foreach ($tree as $bid => $b): ?>
                    <option value="<?php echo $bid; ?>"<?php echo $bid === $currentBrand ? ' selected' : ''; ?>><?php echo store_e($b['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="model_id">Model *</label>
            <select id="model_id" name="model_id" data-model-pick required>
                <option value="">Choose a model</option>
                <?php foreach ($tree as $bid => $b): foreach ($b['models'] as $mid => $m): ?>
                    <option value="<?php echo $mid; ?>" data-brand="<?php echo $bid; ?>" data-body="<?php echo store_e($m['body_type'] ?? ''); ?>"<?php echo $mid === $currentModel ? ' selected' : ''; ?>><?php echo store_e($m['name']); ?></option>
                <?php endforeach; endforeach; ?>
            </select>
        </div>
    </div>
    <div class="form-group">
        <label for="trim_level">Trim</label>
        <input id="trim_level" type="text" name="trim_level" maxlength="80" value="<?php echo store_e($car['trim_level'] ?? ''); ?>" placeholder="e.g. LE, XLE, GR Sport, VX">
        <span class="muted small">Shown after the model name, e.g. “2022 Toyota Corolla <strong>LE</strong>”. Missing a brand or model? <a href="brands.php" target="_blank">Manage brands &amp; models</a></span>
    </div>
    <?php
    $allVersions = store_db()->query("SELECT version_id, model_id, name FROM model_versions ORDER BY sort_order, version_id")->fetchAll(PDO::FETCH_ASSOC);
    $currentVersion = (int)($car['version_id'] ?? 0);
    ?>
    <div class="form-group">
        <label for="version_id">Version (optional)</label>
        <select id="version_id" name="version_id" data-version-pick>
            <option value="">No version — I'll enter specs myself</option>
            <?php foreach ($allVersions as $ver): ?>
                <option value="<?php echo (int)$ver['version_id']; ?>" data-model="<?php echo (int)$ver['model_id']; ?>"<?php echo (int)$ver['version_id'] === $currentVersion ? ' selected' : ''; ?>><?php echo store_e($ver['name']); ?></option>
            <?php endforeach; ?>
        </select>
        <span class="muted small">The car page shows the chosen version's full specifications (engine, dimensions, safety…). Versions are set up under <a href="brands.php" target="_blank">Brands &amp; models</a> → Details &amp; colours.</span>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label for="year">Year *</label>
            <input id="year" type="number" name="year" min="1900" max="<?php echo date('Y') + 1; ?>" value="<?php echo store_e($car['year']); ?>" required>
        </div>
        <div class="form-group">
            <label for="price">Price (₵) *</label>
            <input id="price" type="number" name="price" min="0" step="0.01" value="<?php echo store_e($car['price']); ?>" required>
        </div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label for="condition">Condition</label>
            <select id="condition" name="condition"><?php echo admin_options(ADMIN_CONDITIONS, (string)$car['condition']); ?></select>
        </div>
        <div class="form-group">
            <label for="body_type">Body type</label>
            <select id="body_type" name="body_type"><?php echo admin_options(STORE_BODY_TYPES, (string)$car['body_type']); ?></select>
        </div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label for="transmission">Transmission</label>
            <select id="transmission" name="transmission"><?php echo admin_options(ADMIN_TRANSMISSIONS, (string)$car['transmission']); ?></select>
        </div>
        <div class="form-group">
            <label for="fuel_type">Fuel</label>
            <select id="fuel_type" name="fuel_type"><?php echo admin_options(ADMIN_FUELS, (string)$car['fuel_type']); ?></select>
        </div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label for="mileage">Mileage (km)</label>
            <input id="mileage" type="number" name="mileage" min="0" value="<?php echo store_e($car['mileage']); ?>">
        </div>
        <div class="form-group">
            <label for="engine_size">Engine size</label>
            <input id="engine_size" type="text" name="engine_size" value="<?php echo store_e($car['engine_size']); ?>" placeholder="e.g. 1.8L, V6">
        </div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label for="color">Colour</label>
            <input id="color" type="text" name="color" value="<?php echo store_e($car['color']); ?>" list="model-colours" autocomplete="off" placeholder="Pick from the model's colours or type one">
            <datalist id="model-colours"></datalist>
            <?php
            // All model colours, so the colour box can suggest the chosen model's colours
            $allColours = [];
            foreach (store_db()->query("SELECT model_id, name FROM model_colors ORDER BY sort_order, color_id") as $mc) {
                $allColours[(int)$mc['model_id']][] = $mc['name'];
            }
            ?>
            <script>window.MODEL_COLOURS = <?php echo json_encode($allColours, JSON_HEX_TAG | JSON_HEX_AMP); ?>;</script>
        </div>
        <div class="form-group">
            <label for="doors">Doors</label>
            <input id="doors" type="number" name="doors" min="0" max="10" value="<?php echo store_e($car['doors']); ?>">
        </div>
    </div>
    <div class="form-group" style="margin-bottom:0;">
        <label for="description">Description</label>
        <textarea id="description" name="description" placeholder="Features, service history, anything a buyer should know..."><?php echo store_e($car['description']); ?></textarea>
    </div>
    <?php $extraSpecs = store_decode_specs($car['extra_specs'] ?? null); $extraCount = array_sum(array_map('count', $extraSpecs)); ?>
    <details class="version-admin-specs"<?php echo $extraCount ? ' open' : ''; ?>>
        <summary>Extra specifications for this car <span class="muted small">(<?php echo $extraCount; ?> added)</span></summary>
        <p class="muted small" style="margin:0.5rem 0 0;">Anything specific to this car, one per line as <strong>Label: Value</strong> (e.g. <em>Seats: Leather</em>). A line with the same label as the version's spec replaces it.</p>
        <div class="spec-edit-grid">
            <?php foreach (STORE_SPEC_GROUPS as $g => [$label, $icon]):
                $lines = '';
                foreach ($extraSpecs[$g] as [$k, $val]) $lines .= $k . ': ' . $val . "\n"; ?>
                <div class="form-group">
                    <label><?php echo store_icon($icon, 14); ?> <?php echo store_e($label); ?></label>
                    <textarea name="extra_<?php echo $g; ?>" rows="3" placeholder="Label: Value"><?php echo store_e(rtrim($lines)); ?></textarea>
                </div>
            <?php endforeach; ?>
        </div>
    </details>
</section>

<script>
(function () {
    var brand = document.querySelector('[data-brand-pick]');
    var model = document.querySelector('[data-model-pick]');
    var body  = document.getElementById('body_type');
    if (!brand || !model) return;
    var all = Array.prototype.slice.call(model.querySelectorAll('option[data-brand]'));
    function filter() {
        var b = brand.value;
        all.forEach(function (o) {
            var show = o.dataset.brand === b;
            o.hidden = !show; o.disabled = !show;
            if (!show && o.selected) model.value = '';
        });
        model.disabled = !b;
    }
    brand.addEventListener('change', filter);
    // Suggest this model's colours in the colour box
    var list = document.getElementById('model-colours');
    function colours() {
        if (!list) return;
        var names = (window.MODEL_COLOURS || {})[model.value] || [];
        list.innerHTML = '';
        names.forEach(function (n) { var o = document.createElement('option'); o.value = n; list.appendChild(o); });
    }
    model.addEventListener('change', colours);
    colours();
    // Only show versions of the chosen model
    var version = document.querySelector('[data-version-pick]');
    function versions() {
        if (!version) return;
        var any = false;
        version.querySelectorAll('option[data-model]').forEach(function (o) {
            var show = o.dataset.model === model.value;
            o.hidden = !show; o.disabled = !show;
            if (show) any = true;
            if (!show && o.selected) version.value = '';
        });
        version.closest('.form-group').style.display = any ? '' : 'none';
    }
    model.addEventListener('change', versions);
    versions();
    // Use the model's usual body type as a starting point
    model.addEventListener('change', function () {
        var o = model.options[model.selectedIndex];
        if (body && o && o.dataset.body) body.value = o.dataset.body;
    });
    filter();
})();
</script>
