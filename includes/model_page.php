<?php
// Model landing page (banner, overview + colours, gallery, versions, compare).
// Included by cars.php when a model is selected. Expects $db, $brand, $model, $modelId.
// Leaves a <div class="content-inner"> open; cars.php closes it after the "for sale" list.

$stmt = $db->prepare("SELECT tagline, description, body_type, hero_image FROM car_models WHERE model_id = :m");
$stmt->execute([':m' => $modelId]);
$info = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

$colors   = store_model_colors($db, $modelId);
$gallery  = store_model_gallery($db, $modelId);
$interiors = store_model_interiors($db, $modelId);
$versions = store_model_versions($db, $modelId);

$stmt = $db->prepare("SELECT c.color FROM cars c WHERE c.model_id = :m AND " . STORE_CAR_FOR_SALE);
$stmt->execute([':m' => $modelId]);
$saleColors = $stmt->fetchAll(PDO::FETCH_COLUMN);
$forSale    = count($saleColors);

$modelName = $brand['name'] . ' ' . $model['name'];
$tall      = in_array($info['body_type'] ?? $model['body_type'] ?? '', ['suv', 'truck', 'van', 'wagon'], true);
$baseHref  = 'cars.php?brand=' . urlencode($brand['slug']) . '&model=' . urlencode($model['slug']);
$testDrive = 'book-test-drive.php';

// Banner picture: banner image → first gallery photo → first colour photo → drawing
$heroImg = $info['hero_image'] ?? null;
if (!$heroImg && $gallery) $heroImg = $gallery[0]['image_url'];
if (!$heroImg) foreach ($colors as $c) if ($c['image_url']) { $heroImg = $c['image_url']; break; }

// Version pictures: the version's own photo → the photo of that version's car for sale → the banner
$versionThumbs = store_car_thumbs($db, array_filter(array_column($versions, 'car_id')));

$selected = 0;
foreach ($colors as $i => $c) if (isset($_GET['color']) && strcasecmp($_GET['color'], $c['name']) === 0) $selected = $i;

// Real photos win: if every colour has its own photo, the picker switches photos.
// Otherwise, if the car has its own 3D model (Admin → 3D showroom), the picker
// paints that instead of switching between drawings. Generic body shapes are not used here.
require_once __DIR__ . '/showroom.php';
$allPhotos  = $colors && count(array_filter($colors, fn($c) => !empty($c['image_url']))) === count($colors);
$srSettings = showroom_model_settings($db, $modelId);
$model3d    = ($colors && !$allPhotos && !empty($srSettings['glb_url'])) ? showroom_model_src($info['body_type'] ?? null, $srSettings) : '';
$model3dMap = $model3d ? showroom_material_map($srSettings) : [];
// File size, so phone users can decide whether to download the 3D model
$model3dMb  = ($model3d && is_file(dirname(__DIR__) . '/' . $model3d)) ? max(1, (int)round(filesize(dirname(__DIR__) . '/' . $model3d) / 1048576)) : 0;
$model3dPhoto = store_model_photos($db)[$modelId] ?? null;

// Which sections exist (for the bottom menu)
$sections = ['overview' => 'Overview'];
if ($interiors) $sections['interior'] = 'Interior';
if ($gallery)  $sections['gallery']  = 'Gallery';
if ($versions) $sections['versions'] = count($versions) === 1 ? 'Version' : 'Versions';
$sections['for-sale'] = 'For sale' . ($forSale ? " ({$forSale})" : '');

// Spec groups that have at least one value in any version (for the compare table)
$usedGroups = [];
foreach ($versions as $v) foreach ($v['specs'] as $g => $rows) if ($rows) $usedGroups[$g] = true;
?>

<!-- 1. Banner -->
<section class="model-hero<?php echo $heroImg ? '' : ' model-hero-plain'; ?>" id="top">
    <?php if ($heroImg): ?>
        <img class="model-hero-bg" src="<?php echo store_e(store_img_src($heroImg)); ?>" alt="">
    <?php elseif ($colors): ?>
        <div class="model-hero-art"><?php echo store_car_svg($colors[0]['hex'], $colors[0]['hex2'], $tall); ?></div>
    <?php endif; ?>
    <div class="model-hero-inner">
        <h1><?php echo store_e($modelName); ?></h1>
        <?php if (!empty($info['tagline'])): ?><p class="model-hero-tag"><?php echo store_e($info['tagline']); ?></p><?php endif; ?>
    </div>
    <div class="model-hero-actions">
        <?php if ($versions): ?>
            <a class="btn btn-white" href="#versions">See <?php echo count($versions) === 1 ? 'version' : 'versions'; ?></a>
        <?php else: ?>
            <a class="btn btn-white" href="#for-sale">See cars for sale</a>
        <?php endif; ?>
        <a class="btn btn-outline-white" href="<?php echo store_e($testDrive); ?>">Book a test drive</a>
    </div>
</section>

<div class="content-inner">

<nav class="breadcrumbs" aria-label="Breadcrumb">
    <a href="index.php">Home</a><span aria-hidden="true">/</span>
    <a href="cars.php?brand=<?php echo store_e(urlencode($brand['slug'])); ?>"><?php echo store_e($brand['name']); ?></a><span aria-hidden="true">/</span>
    <span><?php echo store_e($model['name']); ?></span>
</nav>

<!-- 2. Overview + colours -->
<section class="showcase model-section" id="overview">
    <h2 class="model-title"><?php echo store_e($modelName); ?></h2>
    <?php if (!empty($info['description'])): ?>
        <p class="showcase-text"><?php echo nl2br(store_e($info['description'])); ?></p>
    <?php endif; ?>

    <?php if ($model3d): ?>
        <script src="<?php echo store_e(store_url('assets/js/model-viewer-setup.js')); ?>?v=1"></script>
        <script type="module" src="https://cdn.jsdelivr.net/npm/@google/model-viewer@3.5.0/dist/model-viewer.min.js"></script>
        <div class="showcase-stage showcase-stage-3d">
            <model-viewer data-model3d data-src="<?php echo store_e($model3d); ?>" alt="3D model of the <?php echo store_e($modelName); ?>"
                camera-controls disable-zoom disable-pan touch-action="pan-y" interaction-prompt="none"
                camera-orbit="142deg 80deg 82%" min-camera-orbit="auto 62deg auto" max-camera-orbit="auto 88deg auto"
                field-of-view="26deg" environment-image="neutral" exposure="1.05" shadow-intensity="1.1" shadow-softness="0.9">
                <div slot="poster" class="showcase-poster<?php echo $model3dPhoto ? ' has-photo' : ''; ?>">
                    <?php if ($model3dPhoto): ?><img src="<?php echo store_e(store_img_src($model3dPhoto)); ?>" alt=""><?php endif; ?>
                    <button type="button" class="btn btn-primary load-3d" data-load-3d>
                        <?php echo store_icon('refresh', 18); ?> <span data-load-3d-text>View in 3D<?php echo $model3dMb ? ' (' . $model3dMb . ' MB)' : ''; ?></span>
                    </button>
                </div>
            </model-viewer>
        </div>
        <p class="showcase-hint muted small"><?php echo store_icon('refresh', 14); ?> Drag to turn the car</p>
        <?php if ($credit3d = showroom_credit_html($srSettings)): ?>
            <p class="model-credit muted small"><?php echo $credit3d; ?></p>
        <?php endif; ?>
    <?php elseif ($colors): ?>
        <div class="showcase-stage" aria-live="polite">
            <?php foreach ($colors as $i => $c): ?>
                <figure class="showcase-shot<?php echo $i === $selected ? ' is-active' : ''; ?>" data-shot="<?php echo $i; ?>">
                    <?php if ($c['image_url']): ?>
                        <img src="<?php echo store_e(store_img_src($c['image_url'])); ?>" alt="<?php echo store_e($modelName . ' in ' . $c['name']); ?>" loading="<?php echo $i === $selected ? 'eager' : 'lazy'; ?>">
                    <?php else: ?>
                        <?php echo store_car_svg($c['hex'], $c['hex2'], $tall); ?>
                    <?php endif; ?>
                </figure>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($colors): ?>
        <div class="showcase-divider"><span>Select a colour</span></div>
        <div class="swatches" role="radiogroup" aria-label="Colour">
            <?php foreach ($colors as $i => $c):
                $count = count(array_filter($saleColors, fn($sc) => store_color_matches($sc, $c['name'])));
                $style = $c['hex2'] ? 'background: linear-gradient(180deg, ' . $c['hex2'] . ' 0 50%, ' . $c['hex'] . ' 50% 100%);' : 'background: ' . $c['hex'] . ';';
            ?>
                <button type="button" class="swatch<?php echo $i === $selected ? ' is-active' : ''; ?>" role="radio"
                        aria-checked="<?php echo $i === $selected ? 'true' : 'false'; ?>" aria-label="<?php echo store_e($c['name']); ?>" title="<?php echo store_e($c['name']); ?>"
                        data-index="<?php echo $i; ?>" data-name="<?php echo store_e($c['name']); ?>" data-count="<?php echo $count; ?>"
                        data-hex="<?php echo store_e($c['hex']); ?>" data-hex2="<?php echo store_e((string)$c['hex2']); ?>"
                        data-href="<?php echo store_e($baseHref . '&color=' . urlencode($c['name'])); ?>">
                    <span class="swatch-dot" style="<?php echo store_e($style); ?>"><?php echo store_icon('check', 16); ?></span>
                </button>
            <?php endforeach; ?>
        </div>
        <p class="model-colour-name" data-color-name><?php echo store_e($colors[$selected]['name']); ?></p>
        <p class="muted small" data-color-stock></p>
        <p class="model-note">Prices and colours may vary depending on the version.</p>
    <?php endif; ?>

    <div class="showcase-actions">
        <a class="btn btn-primary btn-lg" href="<?php echo store_e($testDrive); ?>"><?php echo store_icon('calendar', 18); ?> Book a test drive</a>
        <a class="btn btn-secondary btn-lg" href="<?php echo store_e(store_url('showroom.php?model=' . (int)$modelId)); ?>"><?php echo store_icon('car', 18); ?> View in 3D</a>
        <?php if ($colors): ?>
            <a class="btn btn-secondary btn-lg" href="#for-sale" data-color-link><span data-color-link-text>See cars for sale</span></a>
        <?php endif; ?>
    </div>
</section>

<?php if ($interiors): ?>
<!-- 2b. Interior: one photo per interior option, switched with the buttons -->
<section class="model-section model-interior" id="interior">
    <h2 class="model-section-title">Interior</h2>
    <div class="interior-stage" aria-live="polite">
        <?php foreach ($interiors as $i => $in): ?>
            <figure class="interior-shot<?php echo $i === 0 ? ' is-active' : ''; ?>" data-interior-shot="<?php echo $i; ?>">
                <img src="<?php echo store_e(store_img_src($in['image_url'])); ?>" alt="<?php echo store_e($modelName . ' interior: ' . $in['name']); ?>" loading="lazy">
            </figure>
        <?php endforeach; ?>
    </div>
    <?php if (count($interiors) > 1): ?>
        <div class="showcase-divider"><span>Select an interior</span></div>
        <div class="interior-options" role="radiogroup" aria-label="Interior">
            <?php foreach ($interiors as $i => $in): ?>
                <button type="button" class="interior-option<?php echo $i === 0 ? ' is-active' : ''; ?>" role="radio"
                        aria-checked="<?php echo $i === 0 ? 'true' : 'false'; ?>" data-interior="<?php echo $i; ?>">
                    <img src="<?php echo store_e(store_img_src($in['image_url'])); ?>" alt="" loading="lazy">
                    <span><?php echo store_e($in['name']); ?></span>
                </button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <p class="model-colour-name" data-interior-name><?php echo store_e($interiors[0]['name']); ?></p>
    <p class="model-note">Interior trims and equipment depend on the version.</p>
</section>
<?php endif; ?>

<?php if ($gallery): ?>
<!-- 3. Gallery -->
<section class="model-section model-gallery" id="gallery">
    <h2 class="model-section-title">Gallery</h2>
    <div class="gallery-track" data-gallery tabindex="0" aria-label="<?php echo store_e($modelName); ?> photos">
        <?php foreach ($gallery as $i => $g): ?>
            <figure class="gallery-item">
                <button type="button" data-lightbox="<?php echo store_e(store_img_src($g['image_url'])); ?>" data-caption="<?php echo store_e($g['caption'] ?? ''); ?>" aria-label="Enlarge photo <?php echo $i + 1; ?>">
                    <img src="<?php echo store_e(store_img_src($g['image_url'])); ?>" alt="<?php echo store_e($g['caption'] ?: $modelName); ?>" loading="lazy">
                </button>
                <?php if (!empty($g['caption'])): ?><figcaption><?php echo store_e($g['caption']); ?></figcaption><?php endif; ?>
            </figure>
        <?php endforeach; ?>
    </div>
    <div class="gallery-controls">
        <button type="button" class="icon-btn" data-gallery-prev aria-label="Previous photos"><?php echo store_icon('arrow-left', 22); ?></button>
        <button type="button" class="icon-btn" data-gallery-next aria-label="Next photos"><?php echo store_icon('arrow', 22); ?></button>
    </div>
    <p class="gallery-hint">Scroll or swipe</p>
    <dialog class="lightbox" data-lightbox-dialog>
        <button type="button" class="icon-btn lightbox-close" data-lightbox-close aria-label="Close"><?php echo store_icon('close', 22); ?></button>
        <img alt="">
        <p class="lightbox-caption"></p>
    </dialog>
</section>
<?php endif; ?>

<?php if ($versions): ?>
<!-- 4. Versions -->
<section class="model-section" id="versions">
    <h2 class="model-section-title"><?php echo count($versions) === 1 ? 'Available version' : 'Available versions'; ?></h2>
    <div class="version-grid<?php echo count($versions) === 1 ? ' is-single' : ''; ?>">
        <?php foreach ($versions as $vi => $v): ?>
            <article class="version-card">
                <h3><?php echo store_e($v['name']); ?></h3>
                <div class="version-img">
                    <?php $vImg = $v['image_url'] ? store_img_src($v['image_url']) : (isset($versionThumbs[(int)$v['car_id']]) ? store_img_src($versionThumbs[(int)$v['car_id']]) : (($mp = store_model_photos($db)[$modelId] ?? $heroImg) ? store_img_src($mp) : null)); ?>
                    <?php if ($vImg): ?>
                        <img src="<?php echo store_e($vImg); ?>" alt="<?php echo store_e($modelName . ' ' . $v['name']); ?>" loading="lazy">
                    <?php endif; ?>
                </div>
                <?php if ($v['sale_price'] !== null): ?>
                    <p class="version-price"><?php echo store_price($v['sale_price']); ?> <small class="version-stock"><?php echo store_icon('check', 13); ?> In stock</small></p>
                <?php elseif ($v['price_from'] !== null): ?>
                    <p class="version-price"><small>From</small> <?php echo store_price($v['price_from']); ?></p>
                <?php endif; ?>
                <div class="version-actions">
                    <?php if ($v['car_id']): ?>
                        <a class="btn btn-primary btn-block" href="car-details.php?id=<?php echo (int)$v['car_id']; ?>"><?php echo store_icon('cart', 18); ?> View &amp; buy</a>
                        <a class="btn btn-secondary btn-block" href="book-test-drive.php?car=<?php echo (int)$v['car_id']; ?>"><?php echo store_icon('calendar', 18); ?> Test drive this version</a>
                    <?php endif; ?>
                    <?php if ($v['datasheet_url']): ?>
                        <a class="btn btn-primary btn-block" href="<?php echo store_e(store_img_src($v['datasheet_url'])); ?>" target="_blank" download>Product datasheet <?php echo store_icon('download', 18); ?></a>
                    <?php endif; ?>
                    <?php if (count($versions) > 1 && $usedGroups): ?>
                        <a class="btn btn-secondary btn-block" href="#compare">Compare <?php echo store_icon('compare', 18); ?></a>
                    <?php endif; ?>
                    <?php if ($usedGroups): ?>
                        <a class="version-compare-link" href="compare.php?v=<?php echo (int)$v['version_id']; ?>"><?php echo store_icon('compare', 15); ?> Compare with other models</a>
                    <?php endif; ?>
                    <?php if (!$v['datasheet_url'] && !$v['car_id'] && count($versions) === 1): ?>
                        <a class="btn btn-primary btn-block" href="<?php echo store_e($testDrive); ?>"><?php echo store_icon('calendar', 18); ?> Book a test drive</a>
                    <?php endif; ?>
                </div>
                <div class="spec-groups">
                    <?php $first = true; foreach (STORE_SPEC_GROUPS as $g => [$label, $icon]): if (empty($v['specs'][$g])) continue; ?>
                        <details class="spec-group"<?php echo $first ? ' open' : ''; ?>>
                            <summary><?php echo store_icon($icon, 20); ?> <span><?php echo store_e($label); ?></span> <?php echo store_icon('chevron', 20); ?></summary>
                            <dl>
                                <?php foreach ($v['specs'][$g] as [$k, $val]): ?>
                                    <dt><?php echo store_e($k); ?></dt><dd><?php echo store_e($val); ?></dd>
                                <?php endforeach; ?>
                            </dl>
                        </details>
                    <?php $first = false; endforeach; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?php if (count($versions) > 1 && $usedGroups): ?>
        <div class="compare" id="compare">
            <h3 class="model-section-sub">Compare versions</h3>
            <div class="table-wrap">
                <table class="compare-table">
                    <thead>
                    <tr><th></th><?php foreach ($versions as $v): ?><th><?php echo store_e($v['name']); ?></th><?php endforeach; ?></tr>
                    </thead>
                    <tbody>
                    <?php if (array_filter(array_column($versions, 'price_from'), fn($p) => $p !== null)): ?>
                        <tr><td>Price from</td><?php foreach ($versions as $v): ?><td><strong><?php echo $v['price_from'] !== null ? store_price($v['price_from']) : '—'; ?></strong></td><?php endforeach; ?></tr>
                    <?php endif; ?>
                    <?php foreach (STORE_SPEC_GROUPS as $g => [$label]): if (empty($usedGroups[$g])) continue;
                        $labels = [];
                        foreach ($versions as $v) foreach ($v['specs'][$g] as [$k]) $labels[$k] = true; ?>
                        <tr class="compare-group"><td colspan="<?php echo count($versions) + 1; ?>"><?php echo store_e($label); ?></td></tr>
                        <?php foreach (array_keys($labels) as $k): ?>
                            <tr>
                                <td><?php echo store_e($k); ?></td>
                                <?php foreach ($versions as $v):
                                    $val = '—';
                                    foreach ($v['specs'][$g] as [$kk, $vv]) if ($kk === $k) $val = $vv; ?>
                                    <td><?php echo store_e($val); ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<!-- Sticky section menu -->
<nav class="model-subnav" aria-label="<?php echo store_e($modelName); ?> sections" data-subnav>
    <?php foreach ($sections as $id => $label): ?>
        <a href="#<?php echo $id; ?>" data-subnav-link="<?php echo $id; ?>"><?php echo store_e($label); ?></a>
    <?php endforeach; ?>
    <a href="<?php echo store_e($testDrive); ?>" class="model-subnav-cta">Book a test drive</a>
</nav>

<script>
(function () {
    // Colour picker
    var swatches = document.querySelectorAll('.swatch');
    if (swatches.length) {
        var shots = document.querySelectorAll('.showcase-shot');
        var nameEl = document.querySelector('[data-color-name]');
        var stockEl = document.querySelector('[data-color-stock]');
        var link = document.querySelector('[data-color-link]');
        var linkText = document.querySelector('[data-color-link-text]');

        // 3D car: paint the body (and the roof, black on two-tone colours)
        var viewer = document.querySelector('[data-model3d]');
        var paint3d = function () {};
        if (viewer) {
            var partMap = <?php echo json_encode((object)$model3dMap, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            var useMap = Object.keys(partMap).length > 0;
            var paint = null;
            var partMats = function (part) {
                return viewer.model ? viewer.model.materials.filter(function (m) {
                    return useMap ? partMap[m.name] === part : m.name === part;
                }) : [];
            };
            var apply = function () {
                if (!paint || !viewer.model) return;
                partMats('Paint').forEach(function (m) { m.pbrMetallicRoughness.setBaseColorFactor(paint.hex); });
                partMats('Roof').forEach(function (m) { m.pbrMetallicRoughness.setBaseColorFactor(paint.hex2 || paint.hex); });
            };
            viewer.addEventListener('load', apply);

            // Photo first: download the 3D model straight away only on a computer with a normal
            // connection. On phones, slow networks or "data saver", wait for a tap.
            var loadBtn = document.querySelector('[data-load-3d]'), loadText = document.querySelector('[data-load-3d-text]');
            var load3d = function () {
                if (viewer.getAttribute('src')) return;
                viewer.setAttribute('src', viewer.dataset.src);
                if (loadBtn) { loadBtn.disabled = true; loadText.textContent = 'Loading 3D…'; }
            };
            viewer.addEventListener('progress', function (e) {
                if (loadText && viewer.getAttribute('src') && e.detail && e.detail.totalProgress < 1) loadText.textContent = 'Loading 3D… ' + Math.round(e.detail.totalProgress * 100) + '%';
            });
            if (loadBtn) loadBtn.addEventListener('click', load3d);
            var conn = navigator.connection || {};
            var bigScreen = window.matchMedia('(pointer: fine) and (min-width: 900px)').matches;
            if (bigScreen && !conn.saveData && !/(^|-)2g|3g/.test(conn.effectiveType || '')) load3d();
            paint3d = function (btn) { paint = { hex: btn.dataset.hex, hex2: btn.dataset.hex2 }; apply(); };
        }

        var pick = function (btn) {
            var i = btn.dataset.index, n = parseInt(btn.dataset.count, 10) || 0;
            swatches.forEach(function (s) { var on = s === btn; s.classList.toggle('is-active', on); s.setAttribute('aria-checked', on ? 'true' : 'false'); });
            shots.forEach(function (s) { s.classList.toggle('is-active', s.dataset.shot === i); });
            paint3d(btn);
            nameEl.textContent = btn.dataset.name;
            stockEl.textContent = n ? n + ' for sale in this colour' : 'Not in stock in this colour right now';
            if (link) {
                link.href = n ? btn.dataset.href + '#for-sale' : 'pages/contact.php?about=' + encodeURIComponent('Hi, I\'m interested in the <?php echo store_e(addslashes($modelName)); ?> in ' + btn.dataset.name + '. When could you get one?');
                linkText.textContent = n ? 'See ' + n + ' in ' + btn.dataset.name : 'Ask about ' + btn.dataset.name;
            }
        };
        swatches.forEach(function (s) { s.addEventListener('click', function () { pick(s); }); });
        document.querySelector('.swatches').addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            var list = Array.prototype.slice.call(swatches);
            var cur = list.findIndex(function (s) { return s.classList.contains('is-active'); });
            var next = list[(cur + (e.key === 'ArrowRight' ? 1 : list.length - 1)) % list.length];
            pick(next); next.focus(); e.preventDefault();
        });
        pick(document.querySelector('.swatch.is-active') || swatches[0]);
    }

    // Interior picker
    var intOpts = document.querySelectorAll('[data-interior]');
    if (intOpts.length) {
        var intName = document.querySelector('[data-interior-name]');
        var pickInterior = function (btn) {
            intOpts.forEach(function (b) { var on = b === btn; b.classList.toggle('is-active', on); b.setAttribute('aria-checked', on ? 'true' : 'false'); });
            document.querySelectorAll('[data-interior-shot]').forEach(function (f) { f.classList.toggle('is-active', f.dataset.interiorShot === btn.dataset.interior); });
            intName.textContent = btn.querySelector('span').textContent;
        };
        intOpts.forEach(function (b) { b.addEventListener('click', function () { pickInterior(b); }); });
        document.querySelector('.interior-options').addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            var list = Array.prototype.slice.call(intOpts);
            var cur = list.findIndex(function (b) { return b.classList.contains('is-active'); });
            var next = list[(cur + (e.key === 'ArrowRight' ? 1 : list.length - 1)) % list.length];
            pickInterior(next); next.focus(); e.preventDefault();
        });
    }

    // Gallery arrows + lightbox
    var track = document.querySelector('[data-gallery]');
    if (track) {
        var step = function (dir) { track.scrollBy({ left: dir * track.clientWidth * 0.8, behavior: 'smooth' }); };
        document.querySelector('[data-gallery-prev]').addEventListener('click', function () { step(-1); });
        document.querySelector('[data-gallery-next]').addEventListener('click', function () { step(1); });
        track.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowRight') { step(1); e.preventDefault(); }
            if (e.key === 'ArrowLeft') { step(-1); e.preventDefault(); }
        });
        var dlg = document.querySelector('[data-lightbox-dialog]');
        document.querySelectorAll('[data-lightbox]').forEach(function (b) {
            b.addEventListener('click', function () {
                dlg.querySelector('img').src = b.dataset.lightbox;
                dlg.querySelector('.lightbox-caption').textContent = b.dataset.caption || '';
                if (dlg.showModal) dlg.showModal(); else window.open(b.dataset.lightbox);
            });
        });
        dlg.querySelector('[data-lightbox-close]').addEventListener('click', function () { dlg.close(); });
        dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
    }

    // Highlight the section currently on screen in the bottom menu
    var links = document.querySelectorAll('[data-subnav-link]');
    if ('IntersectionObserver' in window && links.length) {
        var map = {};
        links.forEach(function (a) { var el = document.getElementById(a.dataset.subnavLink); if (el) map[a.dataset.subnavLink] = el; });
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (en.isIntersecting) links.forEach(function (a) { a.classList.toggle('is-active', a.dataset.subnavLink === en.target.id); });
            });
        }, { rootMargin: '-45% 0px -50% 0px' });
        Object.keys(map).forEach(function (k) { io.observe(map[k]); });
    }
})();
</script>
