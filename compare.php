<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Compare up to 3 side by side, from the link so a comparison can be shared:
//   ?v=1,2,3   model versions (spec sheets from the model pages, e.g. Lexus RX 350 vs Honda Pilot)
//   ?ids=1,2,3 cars listed for sale
require_once __DIR__ . '/includes/store.php';

const COMPARE_MAX = 3;

$db = store_db();

function compare_ids($raw): array {
    if (is_array($raw)) $raw = implode(',', $raw);
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$raw)), fn($i) => $i > 0)));
    return array_slice($ids, 0, COMPARE_MAX);
}

function compare_link(array $ids, string $param = 'ids'): string {
    return 'compare.php' . ($ids ? '?' . $param . '=' . implode(',', $ids) : '');
}

$ids  = compare_ids($_GET['ids'] ?? '');
$vids = compare_ids($_GET['v'] ?? '');

// "Add" selects: put the new one on the end and reload with a clean link
if (isset($_GET['add']) || isset($_GET['addv'])) {
    $isVersion = isset($_GET['addv']);
    $list = $isVersion ? $vids : $ids;
    $add = (int)($isVersion ? $_GET['addv'] : $_GET['add']);
    if ($add > 0 && !in_array($add, $list, true) && count($list) < COMPARE_MAX) $list[] = $add;
    header('Location: ' . compare_link($list, $isVersion ? 'v' : 'ids'));
    exit;
}
// A tidy link after the start form (v[]=1&v[]=2 → v=1,2)
if (is_array($_GET['v'] ?? null)) {
    header('Location: ' . compare_link($vids, 'v'));
    exit;
}

$versionsMode = (bool)$vids;

// Every model version, for the "choose a car" selects: [brand model => [version_id => name]]
$versionChoices = [];
$versionCount = 0;
try {
    $rows = $db->query("
        SELECT v.version_id, v.name, m.name AS model, b.name AS brand
        FROM model_versions v
        JOIN car_models m ON m.model_id = v.model_id
        JOIN car_brands b ON b.brand_id = m.brand_id
        ORDER BY b.sort_order = 0, b.sort_order, b.name, m.sort_order = 0, m.sort_order, m.name, v.sort_order, v.version_id
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) $versionChoices[$r['brand'] . ' ' . $r['model']][(int)$r['version_id']] = $r['name'];
    $versionCount = count($rows);
} catch (Exception $e) {}

function compare_version_options(array $choices, array $exclude = []): string {
    $html = '';
    foreach ($choices as $group => $list) {
        $opts = '';
        foreach ($list as $id => $name) {
            if (!in_array($id, $exclude, true)) $opts .= '<option value="' . $id . '">' . store_e($name) . '</option>';
        }
        if ($opts !== '') $html .= '<optgroup label="' . store_e($group) . '">' . $opts . '</optgroup>';
    }
    return $html;
}

// Spec sheets lined up by label: [group label => [[label, [value per item]], ...]]
function compare_spec_sections(array $sheets, array $skip = []): array {
    $sections = [];
    foreach (STORE_SPEC_GROUPS as $g => [$groupLabel]) {
        $labels = [];
        foreach ($sheets as $sheet) {
            foreach ($sheet[$g] ?? [] as [$label]) {
                $k = mb_strtolower($label);
                if (!in_array($k, $skip, true) && !isset($labels[$k])) $labels[$k] = $label;
            }
        }
        if (!$labels) continue;
        $rows = [];
        foreach ($labels as $k => $label) {
            $vals = [];
            foreach ($sheets as $sheet) {
                $v = '';
                foreach ($sheet[$g] ?? [] as [$l, $val]) if (mb_strtolower($l) === $k) { $v = $val; break; }
                $vals[] = $v;
            }
            $rows[] = [$label, $vals];
        }
        $sections[$groupLabel] = $rows;
    }
    return $sections;
}

$items = [];      // what is being compared (cars or versions)
$sections = [];
$canAdd = false;

if ($versionsMode) {
    // ---------- Model versions ----------
    try {
        $in = implode(',', array_fill(0, count($vids), '?'));
        $stmt = $db->prepare("
            SELECT v.version_id, v.name, v.price_from, v.image_url, v.specs,
                   m.name AS model, m.slug AS model_slug, m.body_type, m.hero_image,
                   b.name AS brand, b.slug AS brand_slug,
                   (SELECT MIN(c.car_id) FROM cars c WHERE c.version_id = v.version_id AND " . STORE_CAR_FOR_SALE . ") AS car_id
            FROM model_versions v
            JOIN car_models m ON m.model_id = v.model_id
            JOIN car_brands b ON b.brand_id = m.brand_id
            WHERE v.version_id IN ($in)
        ");
        $stmt->execute($vids);
        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $byId[(int)$row['version_id']] = $row;
        foreach ($vids as $id) if (isset($byId[$id])) $items[] = $byId[$id];
    } catch (Exception $e) {}
    $vids = array_map(fn($v) => (int)$v['version_id'], $items);
    $canAdd = count($items) < COMPARE_MAX && $versionCount > count($items);

    $sections['Key facts'] = [
        ['Price from', array_map(fn($v) => $v['price_from'] !== null ? strip_tags(store_price($v['price_from'])) : '', $items), 'best' => 'low:price_from'],
        ['Model',      array_map(fn($v) => $v['brand'] . ' ' . $v['model'], $items)],
        ['Body type',  array_map(fn($v) => store_label($v['body_type']), $items)],
    ];
    $sections += compare_spec_sections(array_map(fn($v) => store_decode_specs($v['specs']), $items));
} elseif ($ids) {
    // ---------- Cars for sale (sold cars still show, so a shared link keeps working) ----------
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("
            SELECT c.car_id, c.model_id, c.version_id, c.extra_specs, c.brand, c.model, c.trim_level, c.year, c.price, c.mileage,
                   c.`condition`, c.body_type, c.doors, c.transmission, c.fuel_type, c.color, c.engine_size, c.status,
                   v.name AS version_name, v.specs AS version_specs
            FROM cars c
            LEFT JOIN model_versions v ON v.version_id = c.version_id AND v.model_id = c.model_id
            WHERE c.car_id IN ($in) AND c.approval_status = 'approved' AND c.status IN ('available', 'sold')
        ");
        $stmt->execute($ids);
        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $byId[(int)$row['car_id']] = $row;
        foreach ($ids as $id) if (isset($byId[$id])) $items[] = $byId[$id];
    } catch (Exception $e) {}
}
$ids    = $versionsMode ? [] : array_map(fn($c) => (int)$c['car_id'], $items);
$thumbs = store_car_thumbs($db, $versionsMode ? array_filter(array_column($items, 'car_id')) : $ids);

// Cars for sale that can still be added
$choices = [];
if (!$versionsMode && count($items) < COMPARE_MAX) {
    try {
        $choices = $db->query("SELECT " . STORE_CAR_COLUMNS . " FROM cars c WHERE " . STORE_CAR_FOR_SALE . " ORDER BY c.brand, c.model, c.year DESC")->fetchAll(PDO::FETCH_ASSOC);
        $choices = array_values(array_filter($choices, fn($c) => !in_array((int)$c['car_id'], $ids, true)));
    } catch (Exception $e) {}
}

if (!$versionsMode && $items) {
    $canAdd = (bool)$choices;
    $km = fn($c) => $c['mileage'] !== null && $c['mileage'] !== '' ? number_format((int)$c['mileage']) . ' km' : '';
    $sections['Key facts'] = [
        ['Price',        array_map(fn($c) => store_price($c['price']), $items), 'best' => 'low:price'],
        ['Year',         array_map(fn($c) => $c['year'] ? (string)(int)$c['year'] : '', $items), 'best' => 'high:year'],
        ['Condition',    array_map(fn($c) => store_label($c['condition']), $items)],
        ['Mileage',      array_map($km, $items), 'best' => 'low:mileage'],
        ['Body type',    array_map(fn($c) => store_label($c['body_type']), $items)],
        ['Doors',        array_map(fn($c) => $c['doors'] ? (string)(int)$c['doors'] : '', $items)],
        ['Colour',       array_map(fn($c) => $c['color'] ? ucfirst(trim($c['color'])) : '', $items)],
        ['Fuel type',    array_map(fn($c) => store_label($c['fuel_type']), $items)],
        ['Transmission', array_map(fn($c) => store_label($c['transmission']), $items)],
        ['Engine size',  array_map(fn($c) => trim((string)$c['engine_size']), $items)],
        ['Version',      array_map(fn($c) => (string)($c['version_name'] ?? ''), $items)],
    ];
    // Full spec sheets (the key facts above are not repeated)
    $sheets = array_map(fn($c) => store_car_specs($c, $c['version_specs'] ? store_decode_specs($c['version_specs']) : null), $items);
    $sections += compare_spec_sections($sheets, ['fuel type', 'transmission', 'engine size']);
}

// Which item wins a row (only when there are 2+ and the values differ)
function compare_best(array $items, string $rule): ?int {
    if (count($items) < 2) return null;
    [$dir, $field] = explode(':', $rule);
    $vals = [];
    foreach ($items as $i => $c) if (($c[$field] ?? null) !== null && $c[$field] !== '') $vals[$i] = (float)$c[$field];
    if (count($vals) < 2 || count(array_unique($vals)) < 2) return null;
    $target = $dir === 'low' ? min($vals) : max($vals);
    $winners = array_keys($vals, $target);
    return count($winners) === 1 ? $winners[0] : null;
}

// "Lexus RX 350" from brand Lexus, model RX, version "RX 350" (or "350")
function compare_version_title(array $v): string {
    return $v['brand'] . ' ' . (stripos($v['name'], $v['model']) === 0 ? $v['name'] : $v['model'] . ' ' . $v['name']);
}

$n = count($items);
$cols = $n + 1 + ($canAdd ? 1 : 0);
store_header('Compare cars', 'compare');
?>

<div class="page-head">
    <div>
        <h1 class="page-title">Compare cars</h1>
        <p class="page-subtitle">Put up to <?php echo COMPARE_MAX; ?> cars side by side and see how their specs differ.</p>
    </div>
    <?php if ($n >= 2): ?>
        <label class="cmp-diff-toggle"><input type="checkbox" id="cmpDiffOnly"> Only show differences</label>
    <?php endif; ?>
</div>

<?php if ($n === 0): ?>
    <?php if ($versionChoices): ?>
        <form class="cmp-start" method="get" action="compare.php">
            <div class="cmp-start-head">
                <span class="cmp-start-icon"><?php echo store_icon('compare', 22); ?></span>
                <div>
                    <h2>Choose the cars to compare</h2>
                    <p>Pick a version of each model. You can add or remove cars on the next page.</p>
                </div>
            </div>
            <div class="cmp-start-fields">
                <?php for ($i = 1; $i <= COMPARE_MAX; $i++): ?>
                    <label>
                        <span>Car <?php echo $i; ?><?php echo $i > 2 ? ' <small>(optional)</small>' : ''; ?></span>
                        <select name="v[]"<?php echo $i === 1 ? ' required' : ''; ?>>
                            <option value="">Choose a car…</option>
                            <?php echo compare_version_options($versionChoices); ?>
                        </select>
                    </label>
                <?php endfor; ?>
            </div>
            <button class="btn btn-primary btn-lg" type="submit"><?php echo store_icon('compare', 18); ?> Compare</button>
        </form>
    <?php else: ?>
        <?php store_empty('compare', 'Nothing to compare yet', 'Cars will appear here once their specifications have been added.', 'cars.php', 'Browse cars'); ?>
    <?php endif; ?>

    <?php if ($choices): ?>
        <form class="cmp-add-inline" method="get" action="compare.php">
            <label for="cmpAddFirst">Or compare cars for sale</label>
            <select id="cmpAddFirst" name="add" required>
                <option value="">Choose a car…</option>
                <?php foreach ($choices as $c): ?>
                    <option value="<?php echo (int)$c['car_id']; ?>"><?php echo store_e(store_car_title($c) . ' · ' . strip_tags(store_price($c['price']))); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-secondary" type="submit">Add</button>
        </form>
    <?php endif; ?>
<?php else: ?>

<div class="cmp-wrap">
    <table class="cmp-table cmp-cols-<?php echo $cols - 1; ?>">
        <thead>
            <tr>
                <th class="cmp-label-col" scope="col"><span class="sr-only">Detail</span></th>
                <?php if ($versionsMode): ?>
                    <?php foreach ($items as $v):
                        $id = (int)$v['version_id'];
                        $title = compare_version_title($v);
                        $others = array_values(array_filter($vids, fn($x) => $x !== $id));
                        $href = 'cars.php?brand=' . urlencode($v['brand_slug']) . '&model=' . urlencode($v['model_slug']);
                        // Version photo → photo of that version's car for sale → model banner
                        $img = $v['image_url'] ?: ($thumbs[(int)$v['car_id']] ?? $v['hero_image']); ?>
                        <th class="cmp-car" scope="col">
                            <a class="cmp-remove" href="<?php echo store_e(compare_link($others, 'v')); ?>" aria-label="Remove <?php echo store_e($title); ?> from comparison" title="Remove"><?php echo store_icon('close', 16); ?></a>
                            <a class="cmp-photo" href="<?php echo store_e($href); ?>">
                                <?php if ($img): ?>
                                    <img src="<?php echo store_e(store_img_src($img)); ?>" alt="<?php echo store_e($title); ?>">
                                <?php else: ?>
                                    <span class="no-photo"><?php echo store_icon('car', 38); ?><small>No photo yet</small></span>
                                <?php endif; ?>
                            </a>
                            <div class="cmp-year"><?php echo store_e($v['brand'] . ' ' . $v['model']); ?></div>
                            <a class="cmp-title" href="<?php echo store_e($href); ?>"><?php echo store_e($title); ?></a>
                            <?php if ($v['price_from'] !== null): ?><div class="cmp-price"><small>From</small> <?php echo store_price($v['price_from']); ?></div><?php endif; ?>
                            <div class="cmp-actions">
                                <a class="btn btn-primary btn-sm" href="<?php echo store_e($href); ?>">See model</a>
                                <a class="btn btn-secondary btn-sm" href="book-test-drive.php"><?php echo store_icon('calendar', 15); ?> Test drive</a>
                            </div>
                        </th>
                    <?php endforeach; ?>
                    <?php if ($canAdd): ?>
                        <th class="cmp-car cmp-add" scope="col">
                            <form method="get" action="compare.php">
                                <input type="hidden" name="v" value="<?php echo store_e(implode(',', $vids)); ?>">
                                <span class="cmp-add-icon"><?php echo store_icon('plus', 26); ?></span>
                                <label for="cmpAdd">Add a car</label>
                                <select id="cmpAdd" name="addv" required data-autosubmit>
                                    <option value="">Choose a car…</option>
                                    <?php echo compare_version_options($versionChoices, $vids); ?>
                                </select>
                                <button class="btn btn-secondary btn-sm cmp-add-btn" type="submit">Add</button>
                            </form>
                        </th>
                    <?php endif; ?>
                <?php else: ?>
                    <?php foreach ($items as $c):
                        $id = (int)$c['car_id'];
                        $title = store_car_title($c, false);
                        $others = array_values(array_filter($ids, fn($x) => $x !== $id));
                        $sold = $c['status'] !== 'available'; ?>
                        <th class="cmp-car" scope="col">
                            <a class="cmp-remove" href="<?php echo store_e(compare_link($others)); ?>" data-compare-remove="<?php echo $id; ?>" aria-label="Remove <?php echo store_e($title); ?> from comparison" title="Remove"><?php echo store_icon('close', 16); ?></a>
                            <a class="cmp-photo" href="car-details.php?id=<?php echo $id; ?>">
                                <?php if (!empty($thumbs[$id])): ?>
                                    <img src="<?php echo store_e(store_img_src($thumbs[$id])); ?>" alt="<?php echo store_e($title); ?>">
                                <?php else: ?>
                                    <span class="no-photo"><?php echo store_icon('car', 38); ?><small>No photo yet</small></span>
                                <?php endif; ?>
                                <?php if ($sold): ?><span class="chip chip-sold">Sold</span><?php endif; ?>
                            </a>
                            <div class="cmp-year"><?php echo (int)$c['year']; ?></div>
                            <a class="cmp-title" href="car-details.php?id=<?php echo $id; ?>"><?php echo store_e($title); ?></a>
                            <div class="cmp-price"><?php echo store_price($c['price']); ?></div>
                            <div class="cmp-actions">
                                <?php if ($sold): ?>
                                    <span class="btn btn-secondary btn-sm" aria-disabled="true">Sold</span>
                                <?php elseif (store_is_logged_in()): ?>
                                    <?php echo store_cart_button((int)$id, store_icon('cart', 15) . ' Add to cart', 'btn btn-primary btn-sm'); ?>
                                <?php else: ?>
                                    <a class="btn btn-primary btn-sm" href="car-details.php?id=<?php echo $id; ?>">View car</a>
                                <?php endif; ?>
                                <?php if (!$sold): ?>
                                    <a class="btn btn-secondary btn-sm" href="book-test-drive.php?car=<?php echo $id; ?>"><?php echo store_icon('calendar', 15); ?> Test drive</a>
                                <?php endif; ?>
                            </div>
                        </th>
                    <?php endforeach; ?>
                    <?php if ($canAdd): ?>
                        <th class="cmp-car cmp-add" scope="col">
                            <form method="get" action="compare.php">
                                <input type="hidden" name="ids" value="<?php echo store_e(implode(',', $ids)); ?>">
                                <span class="cmp-add-icon"><?php echo store_icon('plus', 26); ?></span>
                                <label for="cmpAdd">Add a car</label>
                                <select id="cmpAdd" name="add" required data-autosubmit>
                                    <option value="">Choose a car…</option>
                                    <?php foreach ($choices as $c): ?>
                                        <option value="<?php echo (int)$c['car_id']; ?>"><?php echo store_e(store_car_title($c) . ' · ' . strip_tags(store_price($c['price']))); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="btn btn-secondary btn-sm cmp-add-btn" type="submit">Add</button>
                            </form>
                        </th>
                    <?php endif; ?>
                <?php endif; ?>
            </tr>
        </thead>
        <?php foreach ($sections as $sectionLabel => $rows): ?>
            <tbody>
                <tr class="cmp-group"><th scope="rowgroup" colspan="<?php echo $cols; ?>"><?php echo store_e($sectionLabel); ?></th></tr>
                <?php foreach ($rows as $row):
                    [$label, $vals] = $row;
                    if (!array_filter($vals, fn($v) => $v !== '')) continue;
                    $norm = array_map(fn($v) => mb_strtolower(trim($v)), $vals);
                    $isDiff = $n >= 2 && count(array_unique($norm)) > 1;
                    $best = isset($row['best']) ? compare_best($items, $row['best']) : null; ?>
                    <tr class="<?php echo $isDiff ? 'is-diff' : 'is-same'; ?>">
                        <th scope="row"><?php echo store_e($label); ?></th>
                        <?php foreach ($vals as $i => $v): ?>
                            <td<?php echo $best === $i ? ' class="is-best"' : ''; ?>>
                                <?php echo $v === '' ? '<span class="muted">—</span>' : store_e($v); ?>
                                <?php if ($best === $i): ?><span class="cmp-best"><?php echo str_starts_with($label, 'Price') ? 'Lowest price' : ($label === 'Year' ? 'Newest' : 'Lowest'); ?></span><?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                        <?php if ($canAdd): ?><td class="cmp-add-cell"></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        <?php endforeach; ?>
    </table>
</div>
<p class="cmp-note muted small" id="cmpNoDiff" hidden>These cars are the same on every detail we have.</p>
<?php if ($versionsMode): ?>
    <p class="cmp-note muted small">A dash (—) means we don't have that detail for this car yet.</p>
<?php endif; ?>

<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    <?php if (!$versionsMode): ?>
    // Keep the browser's list of cars for sale in step with this page
    var ids = <?php echo json_encode($ids); ?>;
    var cars = <?php echo json_encode(array_map(fn($c) => [
        'id' => (int)$c['car_id'],
        'title' => store_car_title($c),
        'img' => !empty($thumbs[(int)$c['car_id']]) ? store_img_src($thumbs[(int)$c['car_id']]) : '',
    ], $items), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var hadQuery = <?php echo isset($_GET['ids']) ? 'true' : 'false'; ?>;
    if (window.CarCompare) {
        if (!hadQuery && !ids.length && CarCompare.list().length) {
            location.replace('compare.php?ids=' + CarCompare.list().map(function (c) { return c.id; }).join(','));
            return;
        }
        CarCompare.set(cars);
    }
    <?php endif; ?>

    var sel = document.querySelector('[data-autosubmit]');
    if (sel) {
        var btn = sel.form.querySelector('.cmp-add-btn');
        if (btn) btn.hidden = true;
        sel.addEventListener('change', function () { if (sel.value) sel.form.submit(); });
    }

    var toggle = document.getElementById('cmpDiffOnly');
    if (toggle) {
        toggle.addEventListener('change', function () {
            document.querySelector('.cmp-table').classList.toggle('diff-only', toggle.checked);
            var any = document.querySelectorAll('.cmp-table tr.is-diff').length > 0;
            document.getElementById('cmpNoDiff').hidden = !(toggle.checked && !any);
        });
    }
});
</script>

<?php store_footer(); ?>
