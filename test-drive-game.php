<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Virtual test drive: a top-down driving game using cars from the showroom.
// Each car's handling comes from its real specs (body type, engine size, gearbox, fuel).
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/showroom.php';
ini_set('serialize_precision', '-1'); // print 7.2, not 7.2000000000000002

$db = store_db();
$loggedIn = store_is_logged_in();

if (empty($_SESSION['game_token'])) $_SESSION['game_token'] = bin2hex(random_bytes(16));

// ---------- Save a finished race (logged-in players) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'score') {
    header('Content-Type: application/json');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!$loggedIn) { echo json_encode(['ok' => false, 'error' => 'login']); exit; }
    if (!hash_equals($_SESSION['game_token'], (string)($in['token'] ?? ''))) { echo json_encode(['ok' => false, 'error' => 'token']); exit; }

    $best  = (int)($in['best_lap_ms'] ?? 0);
    $total = (int)($in['total_ms'] ?? 0);
    $label = mb_substr(trim((string)($in['car_label'] ?? '')), 0, 160);
    // Reject impossible times (a lap can't be done in under 8 seconds)
    if ($best < 8000 || $best > 600000 || $total < $best * 3 || $total > 1800000 || $label === '') {
        echo json_encode(['ok' => false, 'error' => 'invalid']);
        exit;
    }
    // Simple flood protection: one saved race every 10 seconds
    if (time() - (int)($_SESSION['game_last_save'] ?? 0) < 10) { echo json_encode(['ok' => false, 'error' => 'slow']); exit; }
    $_SESSION['game_last_save'] = time();

    $db->prepare("INSERT INTO game_scores (user_id, car_label, car_id, model_id, best_lap_ms, total_ms) VALUES (:u, :l, :c, :m, :b, :t)")
       ->execute([
           ':u' => (int)$_SESSION['user_id'], ':l' => $label,
           ':c' => (int)($in['car_id'] ?? 0) ?: null, ':m' => (int)($in['model_id'] ?? 0) ?: null,
           ':b' => $best, ':t' => $total,
       ]);
    $rank = (int)$db->query("SELECT COUNT(*) + 1 FROM (SELECT user_id, MIN(best_lap_ms) b FROM game_scores GROUP BY user_id) x WHERE x.b < " . $best)->fetchColumn();
    echo json_encode(['ok' => true, 'rank' => $rank]);
    exit;
}

// ---------- Turn specs into handling numbers ----------
function game_color_hex(?string $colorText, array $modelColors): string {
    foreach ($modelColors as $mc) if (store_color_matches($colorText, $mc['name'])) return $mc['hex'];
    $map = [
        'white' => '#F2F2F2', 'pearl' => '#ECEEEC', 'black' => '#151515', 'silver' => '#C0C4C8', 'grey' => '#6B7280', 'gray' => '#6B7280',
        'red' => '#C62828', 'maroon' => '#6B0F1A', 'blue' => '#1E4FA3', 'navy' => '#1F2A5A', 'green' => '#2E7D32', 'yellow' => '#F2C200',
        'orange' => '#F57C00', 'brown' => '#6D4C41', 'gold' => '#C9A227', 'beige' => '#D8C7A3', 'purple' => '#5E35B1',
    ];
    $t = strtolower((string)$colorText);
    foreach ($map as $word => $hex) if (strpos($t, $word) !== false) return $hex;
    return '#B0B5BB';
}

// Real numbers from a version's spec sheet: horsepower, torque, kerb weight, drive type.
function game_spec_numbers(array $specs): array {
    $find = function (string $label) use ($specs): string {
        foreach ($specs as $rows) foreach ((array)$rows as $row) if (is_array($row) && strcasecmp((string)($row[0] ?? ''), $label) === 0) return (string)($row[1] ?? '');
        return '';
    };
    $num = fn(string $s) => (float)str_replace(',', '', $s);
    $hp = null;
    $p = $find('Power');
    if (preg_match('/([\d,.]+)\s*(hp|PS|bhp)/i', $p, $m)) $hp = $num($m[1]);
    elseif (preg_match('/([\d,.]+)\s*kW/i', $p, $m)) $hp = round($num($m[1]) * 1.341);
    $nm = preg_match('/([\d,.]+)\s*Nm/i', $find('Torque'), $m) ? $num($m[1]) : null;
    $kg = preg_match('/([\d,.]+)\s*kg/i', $find('Kerb weight'), $m) ? $num($m[1]) : null;
    $drive = strtolower($find('Drive'));
    // 4WD/AWD wins if it's mentioned (e.g. "Full-time 4WD, front and rear locking diffs"); "4x2"/"2WD" means two-wheel drive
    // What comes as standard counts: "Rear-wheel drive as standard; 4WD optional" is two-wheel drive
    $awd = $drive !== '' && !preg_match('/\b(2wd|4x2)\b/', $drive) && !preg_match('/^(rear|front)-wheel drive/', $drive)
        && (bool)preg_match('/4x4|4wd|awd|all-wheel|all wheel|four-wheel|permanent all/', $drive);
    // Official performance figures, when the spec sheet has them
    $z100 = preg_match('/([\d.]+)\s*s/', $find('0–100 km/h') ?: $find('0-100 km/h'), $m) ? (float)$m[1] : null;
    $vmax = preg_match('/([\d,]+)\s*km\/h/', $find('Top speed'), $m) ? $num($m[1]) : null;
    return [
        'hp' => $hp && $hp > 40 && $hp < 1200 ? $hp : null,
        'nm' => $nm && $nm > 50 && $nm < 2000 ? $nm : null,
        'kg' => $kg && $kg > 700 && $kg < 4500 ? $kg : null,
        'awd' => (bool)$awd,
        'drive' => $find('Drive'),
        'z100' => $z100 && $z100 > 2 && $z100 < 25 ? $z100 : null,
        'vmax' => $vmax && $vmax > 100 && $vmax < 420 ? $vmax : null,
    ];
}

// Turn a car into handling numbers for the game. Uses the real horsepower, weight and drive
// type when the version has a spec sheet, otherwise an estimate from body type and engine size.
function game_stats(string $body, string $transmission, string $fuel, ?string $engine, array $real = []): array {
    // Engine size in litres (only used for estimates)
    $litres = null;
    $e = strtolower((string)$engine);
    if (preg_match('/(\d+(?:\.\d+)?)\s*l/', $e, $m)) $litres = (float)$m[1];
    elseif (preg_match('/(\d{3,4})\s*cc/', $e, $m)) $litres = (int)$m[1] / 1000;
    elseif (preg_match('/v\s*(6|8|10|12)/', $e, $m)) $litres = ['6' => 3.5, '8' => 5.0, '10' => 5.2, '12' => 6.0][$m[1]];
    elseif (preg_match('/^\s*(\d(?:\.\d)?)\s*$/', $e, $m)) $litres = (float)$m[1];
    $defaults = ['hatchback' => 1.3, 'sedan' => 1.8, 'wagon' => 1.8, 'coupe' => 3.0, 'convertible' => 2.5, 'suv' => 2.5, 'truck' => 2.8, 'van' => 2.7];
    if (!$litres || $litres < 0.6 || $litres > 8) $litres = $defaults[$body] ?? 1.8;

    // Estimates when the spec sheet has no figure: power per litre (diesel lower, modern petrol 2.0 L+ usually turbo),
    // weight from body type plus engine size
    $hpPerLitre = $fuel === 'diesel' ? 78 : ($litres >= 2.0 ? 110 : 85);
    $hp = $real['hp'] ?? round($litres * $hpPerLitre);
    $kg = $real['kg'] ?? round((['hatchback' => 1050, 'sedan' => 1250, 'coupe' => 1300, 'convertible' => 1350, 'wagon' => 1350, 'suv' => 1550, 'van' => 1700, 'truck' => 1650][$body] ?? 1300) + $litres * 170);
    $awd = !empty($real['awd']);
    $hpPerTonne = $hp / ($kg / 1000);

    // 0–100 km/h (rough estimate from power-to-weight; all-wheel drive launches better)
    $zeroTo100 = 1.1 + 1000 / ($hpPerTonne + 10);
    if ($awd) $zeroTo100 *= 0.95;
    if ($fuel === 'electric') $zeroTo100 *= 0.8;
    if ($transmission === 'manual') $zeroTo100 *= 1.04;
    $zeroTo100 = max(3.0, min(16, $zeroTo100));
    if (!empty($real['z100'])) $zeroTo100 = (float)$real['z100'];      // official figure wins

    // Top speed (estimate): more power = faster, big boxy bodies are limited by drag
    $drag = ['truck' => 0.82, 'van' => 0.82, 'suv' => 0.92][$body] ?? 1.0;
    $cap = ['truck' => 200, 'van' => 190, 'suv' => 235][$body] ?? 260;   // most big SUVs and pick-ups are limited
    $topKmh = max(150, min($cap, (145 + $hp * 0.3) * $drag));
    if (!empty($real['vmax'])) $topKmh = (float)$real['vmax'];         // official figure wins

    // Handling: body shape, weight and grip
    $grip = (['hatchback' => 9.5, 'coupe' => 10.5, 'convertible' => 9.5, 'sedan' => 9.2, 'wagon' => 8.7, 'suv' => 7.6, 'van' => 6.6, 'truck' => 6.6][$body] ?? 8.5)
          + ($awd ? 0.8 : 0) - max(0, ($kg - 1400) / 1000) * 1.2;
    $turn = (['hatchback' => 3.1, 'coupe' => 3.0, 'convertible' => 2.9, 'sedan' => 2.8, 'wagon' => 2.65, 'suv' => 2.45, 'van' => 2.2, 'truck' => 2.2][$body] ?? 2.6)
          - max(0, ($kg - 1400) / 1000) * 0.25;
    $grip = max(5.5, min(11.5, $grip));
    $turn = max(1.95, min(3.2, $turn));

    return [
        'top'     => round($topKmh / 0.36),                 // px/s (0.36 km/h per px/s)
        'accel'   => round(2600 / $zeroTo100),              // px/s²: quicker cars pull harder
        'brake'   => round(560 * 1500 / max(1100, $kg) * 0.9 + 120),
        'grip'    => round($grip, 2),
        'turn'    => round($turn, 2),
        'size'    => ['hatchback' => [38, 18], 'coupe' => [42, 19], 'convertible' => [42, 19], 'sedan' => [44, 19], 'wagon' => [46, 20], 'suv' => [46, 21], 'van' => [50, 22], 'truck' => [52, 22]][$body] ?? [44, 19],
        'gears'   => $transmission === 'manual' ? 5 : 6,
        // What the card shows
        'hp'      => (int)$hp,
        'kg'      => (int)$kg,
        'awd'     => $awd,
        'drive_known' => !empty($real['drive']),
        'real_hp' => isset($real['hp']),
        'real_kg' => isset($real['kg']),
        'real_z100' => !empty($real['z100']),
        'real_top'  => !empty($real['vmax']),
        'top_kmh' => (int)round($topKmh),
        'z100'    => round($zeroTo100, 1),
        'handle'  => round($grip * 0.6 + $turn * 4, 2),     // raw handling score, scaled later
    ];
}

// ---------- Cars you can drive: cars for sale, then showroom models ----------
$drivable = [];
$colorsByModel = [];
foreach ($db->query("SELECT model_id, name, hex, hex2 FROM model_colors ORDER BY sort_order, color_id") as $mc) {
    $colorsByModel[(int)$mc['model_id']][] = ['name' => $mc['name'], 'hex' => $mc['hex'], 'hex2' => $mc['hex2']];
}
// Used when a model has no colours set up yet
const GAME_DEFAULT_COLOURS = [
    ['name' => 'White', 'hex' => '#F2F2F2', 'hex2' => null], ['name' => 'Silver', 'hex' => '#BFC5C8', 'hex2' => null],
    ['name' => 'Grey', 'hex' => '#6B7280', 'hex2' => null], ['name' => 'Black', 'hex' => '#151515', 'hex2' => null],
    ['name' => 'Red', 'hex' => '#B3261E', 'hex2' => null], ['name' => 'Blue', 'hex' => '#1F3F8F', 'hex2' => null],
];

// Colour choices for a car: the model's colours (the car's own colour first if it matches).
function game_colour_choices(?string $carColour, array $modelColours): array {
    $list = $modelColours ?: GAME_DEFAULT_COLOURS;
    $selected = 0;
    if ($carColour) {
        $found = false;
        foreach ($list as $i => $c) if (store_color_matches($carColour, $c['name'])) { $selected = $i; $found = true; break; }
        if (!$found && !$modelColours) {
            array_unshift($list, ['name' => ucfirst($carColour), 'hex' => game_color_hex($carColour, []), 'hex2' => null]);
        }
    }
    return [$list, $selected];
}

// Real 3D models (with paint map and credit) and photos for each showroom model
$model3d = [];
try {
    showroom_ensure_tables($db);
    foreach ($db->query("SELECT model_id, glb_url, material_map, credit_title, credit_author, credit_url, credit_license, credit_changes FROM showroom_models WHERE glb_url IS NOT NULL") as $r) {
        $model3d[(int)$r['model_id']] = [
            'glb' => store_model_url($r['glb_url']),
            'glbMb' => store_model_mb((string)$r['glb_url']),
            'matMap' => json_decode((string)$r['material_map'], true) ?: new stdClass(),
            'credit' => showroom_credit_html($r),
        ];
    }
} catch (Exception $e) {}
$modelPhoto = [];
foreach ($db->query("SELECT model_id, hero_image FROM car_models WHERE hero_image IS NOT NULL AND hero_image <> ''") as $r) {
    $modelPhoto[(int)$r['model_id']] = store_img_src($r['hero_image']);
}
foreach (store_model_photos($db) as $mid => $img) $modelPhoto[$mid] = store_img_src($img);   // real car photos win

$cars = $db->query("SELECT " . STORE_CAR_COLUMNS . ", c.engine_size, v.specs AS version_specs FROM cars c
                     LEFT JOIN model_versions v ON v.version_id = c.version_id
                     WHERE " . STORE_CAR_FOR_SALE . " ORDER BY c.brand, c.model, c.price")->fetchAll(PDO::FETCH_ASSOC);
$thumbs = store_car_thumbs($db, array_column($cars, 'car_id'));
foreach ($cars as $c) {
    $drivable[] = [
        'key' => 'car-' . $c['car_id'], 'car_id' => (int)$c['car_id'], 'model_id' => (int)$c['model_id'],
        'label' => store_car_title($c), 'sub' => 'For sale · ' . store_price($c['price']),
        'img' => isset($thumbs[$c['car_id']]) ? store_img_src($thumbs[$c['car_id']]) : null,
        'focus' => store_img_focus($thumbs[$c['car_id']] ?? null),
        'color' => game_color_hex($c['color'], $colorsByModel[(int)$c['model_id']] ?? []),
        'colors' => ($cc = game_colour_choices($c['color'], $colorsByModel[(int)$c['model_id']] ?? []))[0], 'colorIndex' => $cc[1],
        'body' => $c['body_type'], 'fuel' => $c['fuel_type'], 'transmission' => $c['transmission'],
        'stats' => game_stats($c['body_type'], $c['transmission'], $c['fuel_type'], $c['engine_size'], game_spec_numbers(store_decode_specs($c['version_specs']))),
        'price' => (float)$c['price'],
        'link' => 'car-details.php?id=' . $c['car_id'], 'book' => 'book-test-drive.php?car=' . $c['car_id'],
    ] + ($model3d[(int)$c['model_id']] ?? []);
}
// Showroom models that have colours set up (so there is always something to drive)
$models = $db->query("
    SELECT m.model_id, m.name, m.slug, m.body_type, b.name AS brand, b.slug AS brand_slug
    FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
    WHERE EXISTS (SELECT 1 FROM model_colors mc WHERE mc.model_id = m.model_id)
      AND NOT EXISTS (SELECT 1 FROM cars c WHERE c.model_id = m.model_id AND " . STORE_CAR_FOR_SALE . ")  -- already in the list as a car for sale
    ORDER BY b.name, m.name
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($models as $m) {
    $body = $m['body_type'] ?: 'sedan';
    $fuel = stripos($m['name'], 'hybrid') !== false ? 'hybrid' : 'petrol';
    $drivable[] = [
        'key' => 'model-' . $m['model_id'], 'car_id' => null, 'model_id' => (int)$m['model_id'],
        'label' => $m['brand'] . ' ' . $m['name'], 'sub' => 'Showroom model · ' . store_label($body),
        'img' => $modelPhoto[(int)$m['model_id']] ?? null, 'color' => $colorsByModel[(int)$m['model_id']][0]['hex'],
        'colors' => $colorsByModel[(int)$m['model_id']], 'colorIndex' => 0,
        'body' => $body, 'fuel' => $fuel, 'transmission' => 'automatic',
        'stats' => game_stats($body, 'automatic', $fuel, null),
        'price' => 0.0,
        'link' => 'cars.php?brand=' . urlencode($m['brand_slug']) . '&model=' . urlencode($m['slug']),
        'book' => 'book-test-drive.php',
    ] + ($model3d[(int)$m['model_id']] ?? []);
}

// Ratings 10–100, scaled across every car in the list so the differences are easy to see
$badges = [];
if ($drivable) {
    $range = function (string $key) use ($drivable) {
        $v = array_map(fn($d) => (float)$d['stats'][$key], $drivable);
        return [min($v), max($v)];
    };
    [$t0, $t1] = $range('top_kmh'); [$z0, $z1] = $range('z100'); [$h0, $h1] = $range('handle');
    $scale = fn($v, $lo, $hi) => $hi > $lo ? (int)round(10 + 90 * ($v - $lo) / ($hi - $lo)) : 60;
    foreach ($drivable as &$d) {
        $d['stats']['r_speed'] = $scale($d['stats']['top_kmh'], $t0, $t1);
        $d['stats']['r_accel'] = $scale($z1 - $d['stats']['z100'], 0, $z1 - $z0);   // lower 0–100 time = better
        $d['stats']['r_hand']  = $scale($d['stats']['handle'], $h0, $h1);
    }
    unset($d);
    // Badges for the standouts
    $best = function (string $key, bool $low = false) use ($drivable) {
        $pick = null;
        foreach ($drivable as $d) if ($pick === null || ($low ? $d['stats'][$key] < $pick['stats'][$key] : $d['stats'][$key] > $pick['stats'][$key])) $pick = $d;
        return $pick['key'] ?? null;
    };
    // Only badges we can stand behind: power is from the spec sheets, handling is the game's own rating.
    // (0–100 and top speed are mostly estimates, so no "Quickest"/"Fastest" badge.)
    foreach ([['hp', false, 'Most powerful'], ['handle', false, 'Best handling in the game']] as [$k, $low, $label]) {
        $badges[$best($k, $low)][] = $label;
    }
}

// Preselect from ?car= or ?model=
$preselect = $drivable[0]['key'] ?? null;
if (!empty($_GET['car']))   foreach ($drivable as $d) if ($d['car_id'] === (int)$_GET['car']) $preselect = $d['key'];
if (!empty($_GET['model'])) foreach ($drivable as $d) if ($d['key'] === 'model-' . (int)$_GET['model']) $preselect = $d['key'];

// Leaderboard: each player's best lap (earliest one if they matched their own best).
// ROW_NUMBER instead of GROUP BY so MySQL 8's only_full_group_by mode (Aiven) accepts it.
$leaders = $db->query("
    SELECT u.first_name, u.last_name, g.car_label, g.best_lap_ms, g.created_at
    FROM (
        SELECT user_id, car_label, best_lap_ms, created_at,
               ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY best_lap_ms ASC, created_at ASC) AS rn
        FROM game_scores
    ) g
    JOIN users u ON u.user_id = g.user_id
    WHERE g.rn = 1
    ORDER BY g.best_lap_ms ASC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC);

function game_time(int $ms): string {
    return sprintf('%d:%02d.%02d', intdiv($ms, 60000), intdiv($ms % 60000, 1000), intdiv($ms % 1000, 10));
}

store_header('Virtual test drive', 'game');
?>

<section class="game-head">
    <span class="finder-badge"><?php echo store_icon('gauge', 16); ?> Game</span>
    <h1>Virtual test drive</h1>
    <p>Pick a car from our showroom and take it for three laps. Every car handles differently — heavier SUVs turn wider, small hatchbacks are nimble, bigger engines pull harder.</p>
</section>

<?php if (empty($drivable)): ?>
    <?php store_empty('car', 'No cars to drive yet', 'Cars appear here as soon as they are in the showroom.', 'cars.php', 'Browse cars'); ?>
<?php else: ?>

<div class="game-layout">
    <div class="game-main">
        <div class="game-stage" data-game>
            <canvas class="game-canvas" aria-label="Driving game"></canvas>

            <div class="game-hud" data-hud hidden>
                <div class="hud-block"><small>Lap</small><strong data-hud-lap>1/3</strong></div>
                <div class="hud-block"><small>Time</small><strong data-hud-time>0:00.00</strong></div>
                <div class="hud-block"><small>Best lap</small><strong data-hud-best>—</strong></div>
                <div class="hud-speed"><strong data-hud-speed>0</strong><small>km/h · <span data-hud-gear>N</span></small></div>
            </div>

            <div class="game-countdown" data-countdown hidden></div>
            <div class="game-toast" data-toast hidden></div>

            <!-- Start / pause / finish overlays -->
            <div class="game-overlay" data-overlay="start">
                <div class="game-panel">
                    <p class="game-panel-car" data-start-car></p>
                    <div class="game-preview" data-preview aria-hidden="true"></div>
                    <p class="model-credit muted small game-credit" data-preview-credit hidden></p>
                    <div class="game-colour">
                        <div class="showcase-divider"><span>Select a colour</span></div>
                        <div class="swatches swatches-sm" role="radiogroup" aria-label="Car colour" data-game-swatches></div>
                        <p class="game-colour-name" data-colour-name></p>
                    </div>
                    <p class="muted small" style="margin:0.2rem 0 0;">3 laps. Stay on the road — the grass slows you down.</p>
                    <button type="button" class="btn btn-primary btn-lg" data-start><?php echo store_icon('arrow', 18); ?> Start engine</button>
                    <div class="game-keys">
                        <span><kbd>↑</kbd><kbd>W</kbd> Accelerate</span>
                        <span><kbd>↓</kbd><kbd>S</kbd> Brake / reverse</span>
                        <span><kbd>←</kbd><kbd>→</kbd> Steer</span>
                        <span><kbd>P</kbd> Pause · <kbd>R</kbd> Restart</span>
                    </div>
                </div>
            </div>
            <div class="game-overlay" data-overlay="pause" hidden>
                <div class="game-panel">
                    <h2>Paused</h2>
                    <div class="game-panel-actions">
                        <button type="button" class="btn btn-primary" data-resume>Resume</button>
                        <button type="button" class="btn btn-secondary" data-restart>Restart</button>
                    </div>
                </div>
            </div>
            <div class="game-overlay" data-overlay="finish" hidden>
                <div class="game-panel">
                    <p class="game-panel-car" data-finish-car></p>
                    <h2>Finished!</h2>
                    <dl class="game-results">
                        <dt>Total time</dt><dd data-res-total></dd>
                        <dt>Best lap</dt><dd data-res-best></dd>
                        <dt>Laps</dt><dd data-res-laps></dd>
                    </dl>
                    <p class="small" data-res-note></p>
                    <div class="game-panel-actions">
                        <a class="btn btn-primary" href="#" data-res-book><?php echo store_icon('calendar', 16); ?> Book a real test drive</a>
                        <button type="button" class="btn btn-secondary" data-restart>Race again</button>
                    </div>
                    <a class="small" href="#" data-res-link>See this car</a>
                </div>
            </div>

            <!-- Touch controls (phones/tablets) -->
            <div class="game-touch" data-touch hidden>
                <div class="touch-group">
                    <button type="button" data-touch-key="left" aria-label="Steer left"><?php echo store_icon('arrow-left', 26); ?></button>
                    <button type="button" data-touch-key="right" aria-label="Steer right"><?php echo store_icon('arrow', 26); ?></button>
                </div>
                <div class="touch-group">
                    <button type="button" data-touch-key="down" aria-label="Brake">BRAKE</button>
                    <button type="button" data-touch-key="up" class="touch-go" aria-label="Accelerate">GO</button>
                </div>
            </div>

            <div class="game-tools">
                <button type="button" class="icon-btn" data-sound aria-label="Sound on/off" title="Sound"><span data-sound-label>🔇</span></button>
                <button type="button" class="icon-btn" data-pause aria-label="Pause" title="Pause (P)">❚❚</button>
            </div>
        </div>

        <div class="game-pick-head">
            <h2 class="section-title">Choose your car</h2>
            <div class="game-pick-tools">
                <div class="game-type-filter" role="group" aria-label="Show">
                    <button type="button" class="is-active" data-game-type="">All</button>
                    <?php foreach (array_unique(array_column($drivable, 'body')) as $bt): ?>
                        <button type="button" data-game-type="<?php echo store_e($bt); ?>"><?php echo store_e(STORE_BODY_TYPES[$bt] ?? ucfirst($bt)); ?>s</button>
                    <?php endforeach; ?>
                </div>
                <label class="game-sort">Sort by
                    <select data-game-sort>
                        <option value="">Model</option>
                        <option value="hp">Most powerful</option>
                        <option value="accel">Quickest 0–100</option>
                        <option value="speed">Top speed</option>
                        <option value="hand">Best handling</option>
                        <option value="price">Price: low to high</option>
                    </select>
                </label>
            </div>
        </div>
        <div class="game-cars" role="radiogroup" aria-label="Car">
            <?php foreach ($drivable as $i => $d): $st = $d['stats']; ?>
                <button type="button" class="game-car<?php echo $d['key'] === $preselect ? ' is-active' : ''; ?>" role="radio"
                        aria-checked="<?php echo $d['key'] === $preselect ? 'true' : 'false'; ?>" data-car-key="<?php echo store_e($d['key']); ?>"
                        data-type="<?php echo store_e($d['body']); ?>" data-order="<?php echo $i; ?>" data-hp="<?php echo $st['hp']; ?>" data-accel="<?php echo $st['z100']; ?>"
                        data-speed="<?php echo $st['top_kmh']; ?>" data-hand="<?php echo $st['handle']; ?>" data-price="<?php echo (float)$d['price']; ?>">
                    <span class="game-car-img">
                        <?php if ($d['img']): ?><img src="<?php echo store_e($d['img']); ?>" alt="" loading="lazy" style="object-position: <?php echo store_e($d['focus'] ?? 'center 60%'); ?>">
                        <?php else: ?><?php echo store_car_svg($d['color'], null, in_array($d['body'], ['suv', 'truck', 'van', 'wagon'], true)); ?><?php endif; ?>
                        <?php if (!empty($badges[$d['key']])): ?><span class="game-badges"><?php foreach ($badges[$d['key']] as $badge): ?><span class="game-badge"><?php echo store_e($badge); ?></span><?php endforeach; ?></span><?php endif; ?>
                    </span>
                    <span class="game-car-info">
                        <strong><?php echo store_e($d['label']); ?></strong>
                        <small><?php echo store_e($d['sub']); ?></small>
                        <span class="game-specs">
                            <span title="<?php echo $st['real_hp'] ? 'Power (from the spec sheet)' : 'Estimated power: no figure on the spec sheet yet'; ?>"><?php echo $st['real_hp'] ? '' : '~'; ?><?php echo $st['hp']; ?> hp</span>
                            <span title="<?php echo $st['real_z100'] ? '0–100 km/h (official figure)' : '0–100 km/h (game estimate)'; ?>">0–100 in <?php echo $st['real_z100'] ? '' : '~'; ?><?php echo number_format($st['z100'], 1); ?> s</span>
                            <?php if ($st['drive_known']): ?><span title="Drive"><?php echo $st['awd'] ? '4x4 / AWD' : '2WD'; ?></span><?php endif; ?>
                            <span title="Gearbox"><?php echo $d['transmission'] === 'manual' ? 'Manual' : 'Auto'; ?></span>
                        </span>
                        <span class="game-bars">
                            <span><em>Top speed</em><i style="--v:<?php echo $st['r_speed']; ?>%"></i><b><?php echo $st['top_kmh']; ?> km/h</b></span>
                            <span><em>Acceleration</em><i style="--v:<?php echo $st['r_accel']; ?>%"></i><b><?php echo $st['r_accel']; ?></b></span>
                            <span><em>Handling</em><i style="--v:<?php echo $st['r_hand']; ?>%"></i><b><?php echo $st['r_hand']; ?></b></span>
                        </span>
                    </span>
                </button>
            <?php endforeach; ?>
        </div>
        <p class="muted small" style="margin-top:0.75rem;">Power, weight and drive come from each version's spec sheet. Bars compare the cars in this list (100 = best). 0–100 times and top speeds are game estimates, not official figures.</p>
    </div>

    <aside class="game-side">
        <section class="card">
            <h2>Leaderboard</h2>
            <p class="muted small" style="margin-top:-0.6rem;">Fastest lap by each player.</p>
            <?php if (empty($leaders)): ?>
                <p class="muted small">No times yet — be the first!</p>
            <?php else: ?>
                <ol class="leaderboard">
                    <?php foreach ($leaders as $i => $l): ?>
                        <li>
                            <span class="lb-pos"><?php echo $i + 1; ?></span>
                            <span class="lb-who"><strong><?php echo store_e(trim($l['first_name'] . ' ' . mb_substr((string)$l['last_name'], 0, 1)) . '.'); ?></strong><small><?php echo store_e($l['car_label']); ?></small></span>
                            <span class="lb-time"><?php echo game_time((int)$l['best_lap_ms']); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
            <?php if (!$loggedIn): ?>
                <p class="small" style="margin:0.8rem 0 0;"><a href="login.php">Log in</a> to save your times to the leaderboard.</p>
            <?php endif; ?>
        </section>
        <section class="card">
            <h2>Your best laps</h2>
            <ul class="my-bests" data-my-bests><li class="muted small">Finish a race to see your times here.</li></ul>
        </section>
    </aside>
</div>

<script>
window.DRIVE_GAME = <?php echo json_encode([
    'cars' => $drivable,
    'selected' => $preselect,
    'loggedIn' => $loggedIn,
    'token' => $_SESSION['game_token'],
    'csrf' => csrf_token(),
    'saveUrl' => 'test-drive-game.php?action=score',
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); ?>;
</script>
<script src="<?php echo store_e(store_url('assets/js/model-viewer-setup.js')); ?>?v=1"></script>
<script type="module" src="https://cdn.jsdelivr.net/npm/@google/model-viewer@3.5.0/dist/model-viewer.min.js"></script>
<script src="assets/js/drive-game.js?v=7"></script>
<script>
// "Choose your car": filter by body type and sort by what matters to the player
(function () {
    var list = document.querySelector('.game-cars');
    if (!list) return;
    var cards = Array.prototype.slice.call(list.children), type = '', sort = '';
    function apply() {
        cards.slice().sort(function (a, b) {
            var d = a.dataset, e = b.dataset;
            if (sort === 'hp')    return e.hp - d.hp;
            if (sort === 'accel') return d.accel - e.accel;
            if (sort === 'speed') return e.speed - d.speed;
            if (sort === 'hand')  return e.hand - d.hand;
            if (sort === 'price') return d.price - e.price;
            return d.order - e.order;
        }).forEach(function (c) { c.hidden = type !== '' && c.dataset.type !== type; list.appendChild(c); });
    }
    document.querySelectorAll('[data-game-type]').forEach(function (b) {
        b.addEventListener('click', function () {
            type = b.dataset.gameType;
            document.querySelectorAll('[data-game-type]').forEach(function (x) { x.classList.toggle('is-active', x === b); });
            apply();
        });
    });
    document.querySelector('[data-game-sort]').addEventListener('change', function (e) { sort = e.target.value; apply(); });
})();
</script>

<?php endif; ?>

<?php store_footer(); ?>
