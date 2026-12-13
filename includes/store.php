<?php
// Shared storefront layout: sidebar navigation, page header/footer,
// product cards and car-photo helpers. Including this file prints nothing.

require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Company details — shown in the footer, on car pages and on the contact page.
// Leave a value empty to hide it.
// Company details (STORE_NAME, STORE_TAGLINE, STORE_PHONE, STORE_EMAIL, STORE_ADDRESS) are defined at the
// end of this file from Admin → Settings (site_settings table), with the defaults in includes/sales.php.

const STORE_BODY_TYPES = [
    'sedan'       => 'Sedan',
    'suv'         => 'SUV',
    'coupe'       => 'Coupe',
    'hatchback'   => 'Hatchback',
    'truck'       => 'Pick-up',
    'van'         => 'Van',
    'convertible' => 'Convertible',
    'wagon'       => 'Wagon',
];

// Relative prefix from the current page back to the project root ("", "../", ...).
function store_base(): string {
    static $base = null;
    if ($base !== null) return $base;

    $root   = realpath(__DIR__ . '/..');
    $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: $root;
    $rel    = trim(str_replace('\\', '/', substr(dirname($script), strlen($root))), '/');
    $base   = $rel === '' ? '' : str_repeat('../', substr_count($rel, '/') + 1);
    return $base;
}

function store_url(string $path = ''): string {
    return store_base() . ltrim($path, '/');
}

/**
 * Address a visitor's browser downloads a 3D model from. Built-in models (assets/models/…) come from
 * MODELS_BASE_URL when it is set in .env — a fast static host (CDN) — instead of this server.
 * Uploaded or external models, and local development (setting empty), use the normal address.
 */
function store_model_url(?string $path): string {
    $path = ltrim((string)$path, '/');
    $base = rtrim((string)env('MODELS_BASE_URL', ''), '/');
    if ($base !== '' && strpos($path, 'assets/models/') === 0) {
        return $base . '/' . substr($path, strlen('assets/models/'));
    }
    return store_img_src($path);
}

/** Download size of a 3D model in whole MB (the pre-gzipped copy visitors actually receive, when there is one). */
function store_model_mb(string $relPath): int {
    $file = dirname(__DIR__) . '/' . ltrim($relPath, '/');
    if ($relPath === '' || !is_file($file)) return 0;
    $bytes = is_file($file . '.gz') ? filesize($file . '.gz') : filesize($file);
    return max(1, (int)round($bytes / 1048576));
}

function store_e($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function store_db(): PDO {
    static $db = null;
    if ($db === null) {
        $db = (new Database())->getConnection();
        store_expire_unpaid_orders($db);   // abandoned checkouts free their cars (includes/sales.php)
    }
    return $db;
}

function store_is_logged_in(): bool {
    return !empty($_SESSION['user_id']);
}

function store_price($amount): string {
    $amount = (float)$amount;
    $decimals = (floor($amount) == $amount) ? 0 : 2;
    return '₵' . number_format($amount, $decimals);
}

function store_label(?string $v): string {
    $v = (string)$v;
    if ($v === 'suv') return 'SUV';
    if ($v === 'truck') return 'Pick-up';
    return ucfirst(str_replace(['-', '_'], ' ', $v));
}

function store_status_badge(?string $status): string {
    $status = (string)$status;
    $tone = [
        'delivered' => 'ok', 'paid' => 'ok', 'completed' => 'ok', 'confirmed' => 'ok', 'approved' => 'ok', 'available' => 'ok',
        'pending' => 'warn', 'pending_payment' => 'warn', 'processing' => 'info', 'shipped' => 'info',
        'cancelled' => 'danger', 'refunded' => 'danger', 'failed' => 'danger', 'rejected' => 'danger', 'sold' => 'danger',
    ][$status] ?? '';
    return '<span class="badge' . ($tone ? ' badge-' . $tone : '') . '">' . store_e(str_replace('_', ' ', $status)) . '</span>';
}

// Columns used wherever a car is shown as a product.
const STORE_CAR_COLUMNS = "c.car_id, c.model_id, c.brand, c.model, c.trim_level, c.year, c.price, c.mileage, c.`condition`,
                           c.body_type, c.doors, c.transmission, c.fuel_type, c.color, c.status, c.created_at";
// Cars customers can buy.
const STORE_CAR_FOR_SALE = "c.status = 'available' AND c.approval_status = 'approved'";

// "2022 Toyota Corolla LE" (or "Toyota Corolla LE" without the year).
function store_car_title(array $car, bool $withYear = true): string {
    $parts = [];
    if ($withYear && !empty($car['year'])) $parts[] = (int)$car['year'];
    foreach (['brand', 'model', 'trim_level'] as $k) {
        if (!empty($car[$k])) $parts[] = trim($car[$k]);
    }
    return implode(' ', $parts);
}

function store_slugify(string $text): string {
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-') ?: 'item';
}

// Brands with their models and how many cars are for sale in each:
// [brand_id => ['name','slug','count','models' => [model_id => ['name','slug','body_type','count']]]]
function store_brand_tree(): array {
    static $tree = null;
    if ($tree !== null) return $tree;
    $tree = [];
    try {
        $rows = store_db()->query("
            SELECT b.brand_id, b.name AS brand, b.slug AS brand_slug,
                   m.model_id, m.name AS model, m.slug AS model_slug, m.body_type, m.hero_image, m.tagline,
                   COUNT(c.car_id) AS n
            FROM car_brands b
            LEFT JOIN car_models m ON m.brand_id = b.brand_id
            LEFT JOIN cars c ON c.model_id = m.model_id AND " . STORE_CAR_FOR_SALE . "
            GROUP BY b.brand_id, m.model_id
            ORDER BY b.sort_order = 0, b.sort_order, b.name, m.sort_order = 0, m.sort_order, m.name
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $bid = (int)$r['brand_id'];
            if (!isset($tree[$bid])) $tree[$bid] = ['name' => $r['brand'], 'slug' => $r['brand_slug'], 'count' => 0, 'models' => []];
            if ($r['model_id'] !== null) {
                $tree[$bid]['models'][(int)$r['model_id']] = [
                    'name' => $r['model'], 'slug' => $r['model_slug'], 'body_type' => $r['body_type'], 'count' => (int)$r['n'],
                    'hero_image' => $r['hero_image'], 'tagline' => $r['tagline'],
                    'photo' => store_model_photos(store_db())[(int)$r['model_id']] ?? $r['hero_image'],
                ];
                $tree[$bid]['count'] += (int)$r['n'];
            }
        }
    } catch (Exception $e) {
        $tree = [];
    }
    return $tree;
}

function store_cart_count(): int {
    if (!store_is_logged_in()) return 0;
    try {
        $stmt = store_db()->prepare("
            SELECT COUNT(*)
            FROM cart_items ci
            JOIN shopping_cart sc ON sc.cart_id = ci.cart_id
            WHERE sc.user_id = :uid AND ci.item_type = 'car'
        ");
        $stmt->execute([':uid' => (int)$_SESSION['user_id']]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

// ---------- Car photos ----------
// The images table uses item_type / item_id / image_path.
// Paths are stored relative to the project root (e.g. "uploads/cars/x.jpg").

function store_img_src(?string $path): string {
    $path = (string)$path;
    if ($path === '' || preg_match('#^(https?:)?//#', $path)) return $path;
    return store_url($path);
}

// Returns [car_id => image path] using the primary photo (or the first one).
// A real photo of each model: the main photo of its cheapest car for sale.
// (Model banners are wide, cropped mood shots, so they make poor thumbnails.)
// Returns [model_id => image path].
function store_model_photos(PDO $db): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    try {
        $rows = $db->query("SELECT c.model_id, c.car_id FROM cars c WHERE " . STORE_CAR_FOR_SALE . " AND c.model_id IS NOT NULL ORDER BY c.price ASC, c.car_id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $first = [];
        foreach ($rows as $r) if (!isset($first[(int)$r['model_id']])) $first[(int)$r['model_id']] = (int)$r['car_id'];
        $thumbs = store_car_thumbs($db, array_values($first));
        foreach ($first as $mid => $cid) if (isset($thumbs[$cid])) $map[$mid] = $thumbs[$cid];
    } catch (Exception $e) {}
    return $map;
}

// Where to crop a photo shown in a wide box. Tall photos usually have the car near the bottom,
// so they are cropped lower; everything else a little below the middle.
function store_img_focus(?string $path): string {
    static $cache = [];
    if (!$path) return 'center 60%';
    if (isset($cache[$path])) return $cache[$path];
    $file = dirname(__DIR__) . '/' . ltrim(parse_url($path, PHP_URL_PATH) ?: $path, '/');
    $size = (strpos($path, '://') === false && is_file($file)) ? @getimagesize($file) : false;
    return $cache[$path] = ($size && $size[1] > $size[0] * 0.95) ? 'center 82%' : 'center 60%';
}

function store_car_thumbs(PDO $db, array $carIds): array {
    $carIds = array_values(array_unique(array_map('intval', $carIds)));
    if (empty($carIds)) return [];

    try {
        $in = implode(',', array_fill(0, count($carIds), '?'));
        $stmt = $db->prepare("
            SELECT item_id, image_path
            FROM images
            WHERE item_type = 'car' AND item_id IN ($in)
            ORDER BY is_primary DESC, display_order ASC, image_id ASC
        ");
        $stmt->execute($carIds);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)$row['item_id'];
            if (!isset($map[$id])) $map[$id] = $row['image_path'];
        }
        return $map;
    } catch (Exception $e) {
        return [];
    }
}

// Returns all photo paths for one car, primary first.
function store_car_gallery(PDO $db, int $carId): array {
    try {
        $stmt = $db->prepare("
            SELECT image_path
            FROM images
            WHERE item_type = 'car' AND item_id = :id
            ORDER BY is_primary DESC, display_order ASC, image_id ASC
        ");
        $stmt->execute([':id' => $carId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return [];
    }
}

function store_save_car_image(PDO $db, int $carId, string $path, bool $isPrimary, int $order = 0): void {
    $stmt = $db->prepare("
        INSERT INTO images (item_type, item_id, image_path, is_primary, display_order)
        VALUES ('car', :id, :url, :is_primary, :ord)
    ");
    $stmt->execute([
        ':id'         => $carId,
        ':url'        => $path,
        ':is_primary' => $isPrimary ? 1 : 0,
        ':ord'        => $order,
    ]);
}

// ---------- Model colours ----------

function store_model_colors(PDO $db, int $modelId): array {
    try {
        $stmt = $db->prepare("SELECT color_id, name, hex, hex2, image_url FROM model_colors WHERE model_id = :m ORDER BY sort_order, color_id");
        $stmt->execute([':m' => $modelId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// Spec groups shown on version cards: key => [label, icon]
const STORE_SPEC_GROUPS = [
    'engine'         => ['Engine', 'gauge'],
    'dimensions'     => ['Dimensions', 'grid'],
    'weight'         => ['Weight & capacities', 'box'],
    'interior'       => ['Interior & comfort', 'user'],
    'passive_safety' => ['Passive safety', 'shield'],
    'active_safety'  => ['Active safety', 'check'],
];

// "Label: Value" lines → [[label, value], ...]
function parse_spec_lines(string $text): array {
    $rows = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode(':', $line, 2));
        $rows[] = [mb_substr($parts[0], 0, 80), mb_substr($parts[1] ?? '', 0, 160)];
    }
    return $rows;
}

// Decodes a specs JSON string into [group => [[label, value], ...]] for every group.
function store_decode_specs(?string $json): array {
    $decoded = json_decode((string)$json, true);
    $specs = [];
    foreach (STORE_SPEC_GROUPS as $key => $_) {
        $specs[$key] = [];
        foreach (($decoded[$key] ?? []) as $pair) {
            if (is_array($pair) && isset($pair[0], $pair[1]) && trim($pair[0]) !== '') $specs[$key][] = [trim($pair[0]), trim($pair[1])];
        }
    }
    return $specs;
}

// Adds rows to a spec group; a row with the same label (any case) replaces the existing one.
function store_spec_merge(array $rows, array $add): array {
    foreach ($add as [$label, $value]) {
        if ($value === '' || $value === null) continue;
        $found = false;
        foreach ($rows as $i => [$l]) {
            if (strcasecmp($l, $label) === 0) { $rows[$i] = [$l, $value]; $found = true; break; }
        }
        if (!$found) $rows[] = [$label, $value];
    }
    return $rows;
}

// Full spec sheet for one car: its own facts + its version's specs + its extra specs.
// Returns ['overview' => [[label, value]...], 'engine' => [...], ...] (empty groups removed).
function store_car_specs(array $car, ?array $versionSpecs): array {
    $overview = [];
    foreach ([
        'Brand' => $car['brand'] ?? '', 'Model' => $car['model'] ?? '',
        'Version' => $car['version_name'] ?? '', 'Trim' => $car['trim_level'] ?? '',
        'Year' => !empty($car['year']) ? (string)(int)$car['year'] : '',
        'Condition' => store_label($car['condition'] ?? ''),
        'Mileage' => isset($car['mileage']) && $car['mileage'] !== null ? number_format((int)$car['mileage']) . ' km' : '',
        'Colour' => !empty($car['color']) ? ucfirst($car['color']) : '',
        'Body type' => store_label($car['body_type'] ?? ''),
        'Doors' => !empty($car['doors']) ? (string)(int)$car['doors'] : '',
    ] as $label => $value) {
        if ($value !== '') $overview[] = [$label, $value];
    }

    $groups = ['overview' => $overview];
    $version = $versionSpecs ?? store_decode_specs(null);
    $extra = store_decode_specs($car['extra_specs'] ?? null);

    // The car's own engine facts come first, then the version's, then this car's extras
    $engineFacts = array_filter([
        ['Fuel type', store_label($car['fuel_type'] ?? '')],
        ['Transmission', store_label($car['transmission'] ?? '')],
        ['Engine size', trim((string)($car['engine_size'] ?? ''))],
    ], fn($r) => $r[1] !== '');

    foreach (STORE_SPEC_GROUPS as $g => $_) {
        $rows = $g === 'engine' ? store_spec_merge(array_values($engineFacts), $version[$g]) : $version[$g];
        if ($g === 'engine') {
            // Keep the car's own fuel/transmission values if the version says something different
            $rows = store_spec_merge($rows, array_values($engineFacts));
        }
        $groups[$g] = store_spec_merge($rows, $extra[$g]);
    }
    return array_filter($groups);
}

function store_model_gallery(PDO $db, int $modelId): array {
    try {
        $stmt = $db->prepare("SELECT photo_id, image_url, caption FROM model_gallery WHERE model_id = :m ORDER BY sort_order, photo_id");
        $stmt->execute([':m' => $modelId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// Interior options of a model: [interior_id, name, image_url], in display order
function store_ensure_interiors_table(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS `model_interiors` (
        `interior_id` INT(11) NOT NULL AUTO_INCREMENT,
        `model_id`    INT(11) NOT NULL,
        `name`        VARCHAR(80) NOT NULL,
        `image_url`   VARCHAR(500) NOT NULL,
        `sort_order`  INT(11) NOT NULL DEFAULT 0,
        `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`interior_id`),
        KEY `idx_mi_model` (`model_id`, `sort_order`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function store_model_interiors(PDO $db, int $modelId): array {
    try {
        store_ensure_interiors_table($db);
        $stmt = $db->prepare("SELECT interior_id, name, image_url, sort_order FROM model_interiors WHERE model_id = :m ORDER BY sort_order, interior_id");
        $stmt->execute([':m' => $modelId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// Versions with their specs decoded: ['specs' => ['engine' => [[label, value], ...], ...]]
function store_model_versions(PDO $db, int $modelId): array {
    try {
        // Also fetch the cheapest car for sale in each version, so the version card can link straight to it
        $stmt = $db->prepare("SELECT mv.version_id, mv.name, mv.price_from, mv.image_url, mv.datasheet_url, mv.specs, mv.sort_order,
                                     (SELECT c.car_id FROM cars c WHERE c.version_id = mv.version_id AND " . STORE_CAR_FOR_SALE . " ORDER BY c.price LIMIT 1) AS car_id,
                                     (SELECT MIN(c.price) FROM cars c WHERE c.version_id = mv.version_id AND " . STORE_CAR_FOR_SALE . ") AS sale_price
                              FROM model_versions mv WHERE mv.model_id = :m ORDER BY mv.sort_order, mv.version_id");
        $stmt->execute([':m' => $modelId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
    foreach ($rows as &$r) {
        $r['specs'] = store_decode_specs($r['specs']);
    }
    return $rows;
}

// Does a car's colour text ("White") match a model colour name ("Pearl White")?
function store_color_matches(?string $carColor, string $colorName): bool {
    $a = strtolower(trim((string)$carColor));
    $b = strtolower(trim($colorName));
    if ($a === '' || $b === '') return false;
    return strpos($b, $a) !== false || strpos($a, $b) !== false;
}

// Drawn side view of a car in the given colour, used until a real photo is uploaded.
// $tall = SUV / truck / van shape, otherwise a saloon shape. $hex2 = roof colour (two-tone).
function store_car_svg(string $hex, ?string $hex2 = null, bool $tall = true): string {
    $body = preg_match('/^#[0-9a-f]{6}$/i', $hex) ? $hex : '#cccccc';
    $roof = $hex2 && preg_match('/^#[0-9a-f]{6}$/i', $hex2) ? $hex2 : $body;
    if ($tall) {
        $shell  = 'M78 236 Q74 200 112 190 L214 176 Q258 120 330 106 L536 100 Q600 100 640 150 L708 166 Q744 176 746 214 L748 250 Q748 266 732 266 L692 266 A64 64 0 0 0 564 266 L266 266 A64 64 0 0 0 138 266 L94 266 Q78 266 78 250 Z';
        $roofP  = 'M300 112 Q318 106 340 105 L536 100 Q584 100 616 124 L606 128 L320 128 Z';
        $win1   = 'M240 174 Q276 128 336 120 L424 118 L424 174 Z';
        $win2   = 'M436 118 L530 116 Q574 118 606 158 L436 174 Z';
        $line   = 'M118 214 L740 206';
    } else {
        $shell  = 'M70 240 Q66 212 104 204 L230 190 Q290 140 360 132 L510 130 Q570 132 622 176 L716 190 Q748 196 750 224 L752 252 Q752 268 736 268 L690 268 A62 62 0 0 0 566 268 L262 268 A62 62 0 0 0 138 268 L86 268 Q70 268 70 254 Z';
        $roofP  = 'M330 138 Q346 133 362 132 L510 130 Q548 131 580 150 L572 154 L344 154 Z';
        $win1   = 'M260 188 Q300 146 360 140 L432 139 L432 188 Z';
        $win2   = 'M444 139 L508 138 Q550 140 590 180 L444 188 Z';
        $line   = 'M112 222 L744 214';
    }
    $wheelY = $tall ? 266 : 268;
    $wheel = function (int $cx) use ($wheelY) {
        return '<circle cx="' . $cx . '" cy="' . $wheelY . '" r="52" fill="#141414"/>'
             . '<circle cx="' . $cx . '" cy="' . $wheelY . '" r="31" fill="#3a3d42"/>'
             . '<circle cx="' . $cx . '" cy="' . $wheelY . '" r="12" fill="#1c1d20"/>';
    };
    $frontX = $tall ? 728 : 732;
    return '<svg class="car-svg" viewBox="0 0 820 340" xmlns="http://www.w3.org/2000/svg" role="img" aria-hidden="true">'
         . '<ellipse cx="412" cy="' . ($wheelY + 44) . '" rx="350" ry="16" fill="rgba(0,0,0,0.16)"/>'
         . '<path d="' . $shell . '" fill="' . $body . '" stroke="rgba(0,0,0,0.18)" stroke-width="2"/>'
         . '<path d="' . $roofP . '" fill="' . $roof . '"/>'
         . '<path d="' . $win1 . '" fill="#1b222c"/><path d="' . $win2 . '" fill="#1b222c"/>'
         . '<path d="' . $line . '" stroke="rgba(255,255,255,0.35)" stroke-width="3" fill="none"/>'
         . '<path d="' . $line . '" stroke="rgba(0,0,0,0.12)" stroke-width="1" fill="none" transform="translate(0 4)"/>'
         . '<rect x="' . ($frontX - 18) . '" y="' . ($tall ? 184 : 202) . '" width="24" height="10" rx="4" fill="#f4f6f8"/>'
         . '<rect x="84" y="' . ($tall ? 200 : 214) . '" width="16" height="10" rx="3" fill="#c81e1e"/>'
         . $wheel(202) . $wheel(628)
         . '</svg>';
}

// ---------- Icons (inline SVG, inherit text colour) ----------

function store_icon(string $name, int $size = 18): string {
    $paths = [
        'home'    => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M10 21v-6h4v6"/>',
        'grid'    => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'tag'     => '<path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
        'car'     => '<path d="M5 17H3v-5l2-5h14l2 5v5h-2"/><path d="M3 12h18"/><circle cx="7.5" cy="17" r="2"/><circle cx="16.5" cy="17" r="2"/><path d="M9.5 17h5"/>',
        'cart'    => '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.7 12.2a2 2 0 0 0 2 1.6h7.7a2 2 0 0 0 2-1.5L21 8H6"/>',
        'user'    => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'box'     => '<path d="M21 8 12 3 3 8v8l9 5 9-5V8Z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>',
        'star'    => '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9L12 3Z"/>',
        'store'   => '<path d="M3 9 4.5 4h15L21 9"/><path d="M3 9h18v2a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0V9Z"/><path d="M5 13v8h14v-8"/>',
        'shield'  => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6l-8-3Z"/><path d="m9 12 2 2 4-4"/>',
        'help'    => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6V14"/><path d="M12 17.5h.01"/>',
        'info'    => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6"/><path d="M12 7.5h.01"/>',
        'mail'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'book'    => '<path d="M4 4h6a3 3 0 0 1 3 3v13a2 2 0 0 0-2-2H4V4Z"/><path d="M20 4h-6a3 3 0 0 0-3 3v13a2 2 0 0 1 2-2h7V4Z"/>',
        'logout'  => '<path d="M15 4h4v16h-4"/><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/>',
        'login'   => '<path d="M15 4h4v16h-4"/><path d="M8 17l5-5-5-5"/><path d="M13 12H3"/>',
        'menu'    => '<path d="M4 6h16"/><path d="M4 12h16"/><path d="M4 18h16"/>',
        'close'   => '<path d="M6 6l12 12"/><path d="M18 6 6 18"/>',
        'search'  => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'plus'    => '<path d="M12 5v14"/><path d="M5 12h14"/>',
        'gauge'   => '<path d="M12 14l4-4"/><path d="M3.5 18a9 9 0 1 1 17 0"/>',
        'fuel'    => '<path d="M4 21V5a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v16"/><path d="M3 21h12"/><path d="M4 10h10"/><path d="M14 8h2a2 2 0 0 1 2 2v6a1.5 1.5 0 0 0 3 0V8l-3-3"/>',
        'gear'    => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
        'calendar'=> '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'lock'    => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'check'   => '<path d="m5 12 5 5L20 7"/>',
        'phone'   => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2Z"/>',
        'heart'   => '<path d="M12 20.5s-7.5-4.6-9.3-9.3C1.4 7.9 3.6 4.5 7 4.5c2 0 3.6 1.1 5 3 1.4-1.9 3-3 5-3 3.4 0 5.6 3.4 4.3 6.7-1.8 4.7-9.3 9.3-9.3 9.3z"/>',
        'share'   => '<circle cx="18" cy="5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="m8.2 10.8 7.6-4.4M8.2 13.2l7.6 4.4"/>',
        'expand'  => '<path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/>',
        'trash'   => '<path d="M4 7h16"/><path d="M10 11v6M14 11v6"/><path d="M6 7l1 13h10l1-13"/><path d="M9 7V4h6v3"/>',
        'arrow'   => '<path d="M5 12h14"/><path d="m13 6 6 6-6 6"/>',
        'back'    => '<path d="M19 12H5"/><path d="m11 18-6-6 6-6"/>',
        'chevron' => '<path d="m6 9 6 6 6-6"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="m21 16-5-5-9 9"/>',
        'compare' => '<path d="M7 7h12"/><path d="m15 3 4 4-4 4"/><path d="M17 17H5"/><path d="m9 13-4 4 4 4"/>',
        'download' => '<path d="M12 4v11"/><path d="m7 10 5 5 5-5"/><path d="M5 20h14"/>',
        'arrow-left' => '<path d="M19 12H5"/><path d="m11 18-6-6 6-6"/>',
        'spark'   => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4"/><path d="m12 8 1.5 2.5L16 12l-2.5 1.5L12 16l-1.5-2.5L8 12l2.5-1.5L12 8Z"/>',
        'users'   => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7"/><path d="M18 14a6.5 6.5 0 0 1 3.5 6"/>',
        'road'    => '<path d="M5 21 9 3"/><path d="m19 21-4-18"/><path d="M12 5v2M12 11v2M12 17v2"/>',
        'wallet'  => '<path d="M3 7a2 2 0 0 1 2-2h13v4"/><rect x="3" y="7" width="18" height="13" rx="2"/><circle cx="16.5" cy="13.5" r="1.5"/>',
        'refresh' => '<path d="M20 11a8 8 0 0 0-14.9-3.9L3 9"/><path d="M3 4v5h5"/><path d="M4 13a8 8 0 0 0 14.9 3.9L21 15"/><path d="M21 20v-5h-5"/>',
        'admin'   => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6l-8-3Z"/>',
    ];
    $d = $paths[$name] ?? $paths['info'];
    return '<svg class="icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" '
         . 'stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
         . $d . '</svg>';
}

// ---------- Layout ----------

function store_nav_link(string $href, string $label, string $icon, string $key, string $active, string $extra = ''): string {
    $cls = $key === $active ? ' class="active" aria-current="page"' : '';
    return '<a href="' . store_e(store_url($href)) . '"' . $cls . '>' . store_icon($icon)
         . '<span>' . store_e($label) . '</span>' . $extra . '</a>';
}

// Body types that have cars for sale, with how many: ['suv' => 30, 'sedan' => 25, …]
function store_body_counts(): array {
    static $counts = null;
    if ($counts !== null) return $counts;
    $counts = [];
    try {
        foreach (store_db()->query("SELECT c.body_type, COUNT(*) n FROM cars c WHERE " . STORE_CAR_FOR_SALE . " AND c.body_type <> '' GROUP BY c.body_type ORDER BY n DESC") as $r) {
            $counts[$r['body_type']] = (int)$r['n'];
        }
    } catch (Exception $e) {}
    return $counts;
}

function store_header(string $title, string $active = '', array $opts = []): void {
    $loggedIn  = store_is_logged_in();
    $role      = $_SESSION['role'] ?? '';
    $firstName = $_SESSION['first_name'] ?? '';
    $lastName  = $_SESSION['last_name'] ?? '';
    $cartCount = store_cart_count();
    $q         = trim($_GET['q'] ?? '');
    $cartBadge = $cartCount > 0 ? '<span class="nav-badge">' . $cartCount . '</span>' : '';
    $extraHead = $opts['head'] ?? '';
    $bodyClass = $opts['body_class'] ?? '';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo store_e($title); ?> · <?php echo store_e(STORE_NAME); ?></title>
    <link rel="preload" href="<?php echo store_e(store_url('assets/fonts/poppins-latin-400-normal.woff2')); ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?php echo store_e(store_url('assets/fonts/poppins-latin-600-normal.woff2')); ?>" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/poppins.css')); ?>?v=1">
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/store.css')); ?>?v=48">
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/glass.css')); ?>?v=12">
    <script>
    // Entrance animations (assets/js/ui.js): hide revealable content only when motion is allowed.
    // If the animation script hasn't started within 3 s, show everything anyway.
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        document.documentElement.classList.add('js-motion');
        setTimeout(function () { if (!window.CJ_MOTION) document.documentElement.classList.remove('js-motion'); }, 3000);
    }
    </script>
    <?php echo $extraHead; ?>
</head>
<body class="store-top <?php echo store_e($bodyClass); ?>">

<aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <div class="sidebar-top">
        <a class="brand" href="<?php echo store_e(store_url('index.php')); ?>">
            <span class="brand-mark"><?php echo store_logo_mark(); ?></span>
            <span class="brand-text"><?php echo store_e(STORE_NAME); ?><small><?php echo store_e(STORE_TAGLINE); ?></small></span>
        </a>
        <button class="icon-btn sidebar-close" type="button" data-nav-close aria-label="Close menu"><?php echo store_icon('close'); ?></button>
    </div>

    <form class="side-search" action="<?php echo store_e(store_url('cars.php')); ?>" method="get" role="search">
        <?php echo store_icon('search', 16); ?>
        <input type="search" name="q" value="<?php echo store_e($q); ?>" placeholder="Search brand or model" aria-label="Search cars">
    </form>

    <nav class="side-nav">
        <div class="nav-group">
            <div class="nav-label">Shop</div>
            <?php
            echo store_nav_link('index.php', 'Home', 'home', 'home', $active);
            echo store_nav_link('cars.php', 'All cars', 'grid', 'cars', $active);
            echo store_nav_link('cars.php?condition=new', 'New cars', 'tag', 'new', $active);
            echo store_nav_link('car-finder.php', 'Find my car', 'spark', 'finder', $active, '<span class="nav-new">Quiz</span>');
            echo store_nav_link('showroom.php', '3D showroom', 'car', 'showroom', $active, '<span class="nav-new">3D</span>');
            echo store_nav_link('compare.php', 'Compare cars', 'compare', 'compare', $active, '<span class="nav-badge" data-compare-count hidden></span>');
            echo store_nav_link('favourites.php', 'Saved cars', 'heart', 'favourites', $active, '<span class="nav-badge" data-fav-count hidden></span>');
            echo store_nav_link('book-test-drive.php', 'Book a test drive', 'calendar', 'testdrive', $active);
            echo store_nav_link('trade-in.php', 'Trade in your car', 'compare', 'tradein', $active);
            echo store_nav_link('licensing.php', 'Licensing & registration', 'shield', 'licensing', $active);
            echo store_nav_link('test-drive-game.php', 'Virtual test drive', 'gauge', 'game', $active, '<span class="nav-new">Game</span>');
            ?>
        </div>

        <div class="nav-group">
            <div class="nav-label">Brands</div>
            <?php foreach (store_brand_tree() as $brand):
                $brandKey  = 'brand:' . $brand['slug'];
                $inBrand   = $active === $brandKey || strpos($active, 'model:' . $brand['slug'] . '/') === 0;
                $brandHref = 'cars.php?brand=' . urlencode($brand['slug']);
            ?>
                <a href="<?php echo store_e(store_url($brandHref)); ?>" class="nav-brand<?php echo $inBrand ? ' active open' : ''; ?>">
                    <span class="dot"></span><span><?php echo store_e($brand['name']); ?></span>
                    <?php if ($brand['count'] > 0): ?><span class="nav-count"><?php echo $brand['count']; ?></span><?php endif; ?>
                </a>
                <?php if ($inBrand && !empty($brand['models'])): ?>
                    <div class="nav-models">
                        <?php foreach ($brand['models'] as $model):
                            $modelKey = 'model:' . $brand['slug'] . '/' . $model['slug']; ?>
                            <a href="<?php echo store_e(store_url($brandHref . '&model=' . urlencode($model['slug']))); ?>"
                               class="nav-model<?php echo $active === $modelKey ? ' active' : ''; ?>">
                                <span><?php echo store_e($model['name']); ?></span>
                                <?php if ($model['count'] > 0): ?><span class="nav-count"><?php echo $model['count']; ?></span><?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <div class="nav-group">
            <div class="nav-label">My account</div>
            <?php
            echo store_nav_link('cart/index.php', 'Cart', 'cart', 'cart', $active, $cartBadge);
            if ($loggedIn) {
                echo store_nav_link('dashboard/orders.php', 'My orders', 'box', 'orders', $active);
                echo store_nav_link('dashboard/test-drives.php', 'My test drives', 'calendar', 'testdrives-mine', $active);
                echo store_nav_link('dashboard/profile.php', 'Profile', 'gear', 'profile', $active);
                if ($role === 'admin') echo store_nav_link('admin/dashboard.php', 'Admin panel', 'admin', 'admin', $active);
            }
            ?>
        </div>

        <div class="nav-group">
            <div class="nav-label">Help</div>
            <?php
            echo store_nav_link('pages/how-it-works.php', 'How it works', 'book', 'how', $active);
            echo store_nav_link('pages/faq.php', 'FAQ', 'help', 'faq', $active);
            echo store_nav_link('pages/about.php', 'About us', 'info', 'about', $active);
            echo store_nav_link('pages/contact.php', 'Contact', 'mail', 'contact', $active);
            ?>
        </div>
    </nav>

    <div class="side-user">
        <?php if ($loggedIn): ?>
            <div class="user-chip">
                <span class="avatar"><?php echo store_e(strtoupper(substr($firstName, 0, 1) . substr($lastName, 0, 1)) ?: 'U'); ?></span>
                <span class="user-meta">
                    <strong><?php echo store_e(trim($firstName . ' ' . $lastName) ?: 'My account'); ?></strong>
                    <small><?php echo $role === 'admin' ? 'Administrator' : 'Customer'; ?></small>
                </span>
                <a class="icon-btn" href="<?php echo store_e(store_url('logout.php')); ?>" title="Log out" aria-label="Log out"><?php echo store_icon('logout'); ?></a>
            </div>
        <?php else: ?>
            <a class="btn btn-primary btn-block" href="<?php echo store_e(store_url('register.php')); ?>">Create account</a>
            <a class="btn btn-ghost btn-block" href="<?php echo store_e(store_url('login.php')); ?>"><?php echo store_icon('login', 16); ?> Log in</a>
        <?php endif; ?>
    </div>
</aside>
<div class="sidebar-backdrop" data-nav-close></div>

<div class="shell">
    <header class="topnav">
        <div class="topnav-inner">
            <button class="icon-btn tn-menu" type="button" data-nav-open aria-label="Open menu"><?php echo store_icon('menu', 22); ?></button>
            <a class="brand tn-brand" href="<?php echo store_e(store_url('index.php')); ?>">
                <span class="brand-mark"><?php echo store_logo_mark(); ?></span>
                <span class="brand-text"><?php echo store_e(STORE_NAME); ?></span>
            </a>

            <nav class="tn-links" aria-label="Main">
                <div class="tn-item tn-has-mega" data-mega>
                    <button type="button" class="tn-link<?php echo in_array($active, ['cars', 'new'], true) || strpos($active, 'brand:') === 0 || strpos($active, 'model:') === 0 ? ' is-active' : ''; ?>" aria-expanded="false" aria-haspopup="true" data-mega-btn>
                        Cars <svg class="tn-caret" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                    <div class="tn-mega" data-mega-panel>
                        <div class="tn-mega-inner">
                            <div class="tn-mega-brands">
                                <?php foreach (store_brand_tree() as $brand): $bHref = 'cars.php?brand=' . urlencode($brand['slug']); ?>
                                    <div class="tn-mega-col">
                                        <a class="tn-mega-brand" href="<?php echo store_e(store_url($bHref)); ?>"><?php echo store_e($brand['name']); ?><?php if ($brand['count']): ?> <small><?php echo (int)$brand['count']; ?></small><?php endif; ?></a>
                                        <?php foreach ($brand['models'] as $model): ?>
                                            <a href="<?php echo store_e(store_url($bHref . '&model=' . urlencode($model['slug']))); ?>"><?php echo store_e($model['name']); ?></a>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="tn-mega-side">
                                <div class="tn-mega-label">Browse by type</div>
                                <div class="tn-types">
                                    <?php foreach (store_body_counts() as $bt => $n): ?>
                                        <a href="<?php echo store_e(store_url('cars.php?body_type=' . urlencode($bt))); ?>"><?php echo store_e(STORE_BODY_TYPES[$bt] ?? ucfirst($bt)); ?> <small><?php echo $n; ?></small></a>
                                    <?php endforeach; ?>
                                </div>
                                <a class="tn-mega-all" href="<?php echo store_e(store_url('cars.php')); ?>">See all cars <?php echo store_icon('arrow', 14); ?></a>
                                <div class="tn-mega-label" style="margin-top:1rem;">Not sure yet?</div>
                                <a class="tn-tool" href="<?php echo store_e(store_url('car-finder.php')); ?>"><?php echo store_icon('spark', 16); ?> <span><strong>Find my car</strong><small>6 quick questions</small></span></a>
                                <a class="tn-tool" href="<?php echo store_e(store_url('compare.php')); ?>"><?php echo store_icon('compare', 16); ?> <span><strong>Compare cars</strong><small>Specs side by side</small></span></a>
                                <a class="tn-tool" href="<?php echo store_e(store_url('test-drive-game.php')); ?>"><?php echo store_icon('gauge', 16); ?> <span><strong>Virtual test drive</strong><small>Drive them in a game</small></span></a>
                            </div>
                        </div>
                    </div>
                </div>
                <a class="tn-link<?php echo $active === 'showroom' ? ' is-active' : ''; ?>" href="<?php echo store_e(store_url('showroom.php')); ?>">3D showroom</a>
                <a class="tn-link<?php echo $active === 'testdrive' ? ' is-active' : ''; ?>" href="<?php echo store_e(store_url('book-test-drive.php')); ?>">Test drive</a>
                <a class="tn-link<?php echo $active === 'tradein' ? ' is-active' : ''; ?>" href="<?php echo store_e(store_url('trade-in.php')); ?>">Trade in</a>
                <a class="tn-link<?php echo $active === 'licensing' ? ' is-active' : ''; ?>" href="<?php echo store_e(store_url('licensing.php')); ?>">Licensing</a>
                <a class="tn-link<?php echo $active === 'finder' ? ' is-active' : ''; ?>" href="<?php echo store_e(store_url('car-finder.php')); ?>">Find my car</a>
            </nav>

            <form class="tn-search" action="<?php echo store_e(store_url('cars.php')); ?>" method="get" role="search">
                <?php echo store_icon('search', 17); ?>
                <input type="search" name="q" value="<?php echo store_e($q); ?>" placeholder="Search cars" aria-label="Search cars">
            </form>

            <div class="tn-actions">
                <a class="icon-btn tn-icon" href="<?php echo store_e(store_url('favourites.php')); ?>" aria-label="Saved cars" title="Saved cars" data-fav-link>
                    <?php echo store_icon('heart', 22); ?>
                    <span class="nav-badge" data-fav-count hidden></span>
                </a>
                <a class="icon-btn tn-icon" href="<?php echo store_e(store_url('cart/index.php')); ?>" aria-label="Cart" title="Cart">
                    <?php echo store_icon('cart', 22); ?>
                    <?php if ($cartCount > 0): ?><span class="nav-badge"><?php echo $cartCount; ?></span><?php endif; ?>
                </a>
                <?php if ($loggedIn): ?>
                    <div class="tn-item tn-account" data-mega>
                        <button type="button" class="tn-avatar" aria-expanded="false" aria-haspopup="true" aria-label="My account" data-mega-btn>
                            <span class="avatar"><?php echo store_e(strtoupper(substr($firstName, 0, 1) . substr($lastName, 0, 1)) ?: 'U'); ?></span>
                        </button>
                        <div class="tn-dropdown" data-mega-panel>
                            <div class="tn-dropdown-head"><strong><?php echo store_e(trim($firstName . ' ' . $lastName) ?: 'My account'); ?></strong><small><?php echo $role === 'admin' ? 'Administrator' : 'Customer'; ?></small></div>
                            <a href="<?php echo store_e(store_url('dashboard/orders.php')); ?>"><?php echo store_icon('box', 16); ?> My orders</a>
                            <a href="<?php echo store_e(store_url('dashboard/test-drives.php')); ?>"><?php echo store_icon('calendar', 16); ?> My test drives</a>
                            <a href="<?php echo store_e(store_url('favourites.php')); ?>"><?php echo store_icon('heart', 16); ?> Saved cars</a>
                            <a href="<?php echo store_e(store_url('dashboard/profile.php')); ?>"><?php echo store_icon('gear', 16); ?> Profile</a>
                            <?php if ($role === 'admin'): ?><a href="<?php echo store_e(store_url('admin/dashboard.php')); ?>"><?php echo store_icon('admin', 16); ?> Admin panel</a><?php endif; ?>
                            <a class="tn-logout" href="<?php echo store_e(store_url('logout.php')); ?>"><?php echo store_icon('logout', 16); ?> Log out</a>
                        </div>
                    </div>
                <?php else: ?>
                    <a class="tn-login" href="<?php echo store_e(store_url('login.php')); ?>">Log in</a>
                    <a class="btn btn-primary btn-sm tn-signup" href="<?php echo store_e(store_url('register.php')); ?>">Sign up</a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <main class="content<?php echo !empty($opts['full']) ? ' content-full' : ''; ?>">
    <?php
}

function store_footer(): void {
    ?>
    </main>

    <footer class="footer">
        <div class="footer-grid">
            <div>
                <div class="footer-brand"><?php echo store_icon('car', 18); ?> <?php echo store_e(STORE_NAME); ?></div>
                <p>Quality new and used cars, inspected and sold directly by <?php echo store_e(STORE_NAME); ?>.</p>
                <?php store_contact_lines(); ?>
            </div>
            <div>
                <h4>Shop</h4>
                <a href="<?php echo store_e(store_url('cars.php')); ?>">All cars</a>
                <a href="<?php echo store_e(store_url('cars.php?condition=new')); ?>">New cars</a>
                <a href="<?php echo store_e(store_url('cars.php?condition=used')); ?>">Used cars</a>
                <a href="<?php echo store_e(store_url('showroom.php')); ?>">3D showroom</a>
                <a href="<?php echo store_e(store_url('compare.php')); ?>">Compare cars</a>
                <a href="<?php echo store_e(store_url('favourites.php')); ?>">Saved cars</a>
                <a href="<?php echo store_e(store_url('test-drive-game.php')); ?>">Virtual test drive</a>
            </div>
            <div>
                <h4>Help</h4>
                <a href="<?php echo store_e(store_url('pages/how-it-works.php')); ?>">How it works</a>
                <a href="<?php echo store_e(store_url('pages/faq.php')); ?>">FAQ</a>
                <a href="<?php echo store_e(store_url('pages/returns.php')); ?>"><?php echo (int)store_setting('return_days'); ?>-day money-back guarantee</a>
                <a href="<?php echo store_e(store_url('trade-in.php')); ?>">Trade in your car</a>
                <a href="<?php echo store_e(store_url('licensing.php')); ?>">Licensing &amp; registration</a>
                <a href="<?php echo store_e(store_url('pages/about.php')); ?>">About us</a>
                <a href="<?php echo store_e(store_url('book-test-drive.php')); ?>">Book a test drive</a>
                <a href="<?php echo store_e(store_url('pages/contact.php')); ?>">Contact</a>
            </div>
            <div>
                <h4>Legal</h4>
                <a href="<?php echo store_e(store_url('pages/terms.php')); ?>">Terms</a>
                <a href="<?php echo store_e(store_url('pages/privacy.php')); ?>">Privacy</a>
            </div>
        </div>
        <div class="footer-bottom">© <?php echo date('Y'); ?> <?php echo store_e(STORE_NAME); ?>. All rights reserved.</div>
    </footer>
</div>

<div class="cmp-tray" id="cmpTray" hidden role="region" aria-label="Cars to compare">
    <div class="cmp-tray-cars" id="cmpTrayCars"></div>
    <div class="cmp-tray-side">
        <div class="cmp-tray-msg" id="cmpTrayMsg" aria-live="polite"></div>
        <div class="cmp-tray-btns">
            <button type="button" class="btn btn-ghost-dark btn-sm" id="cmpClear">Clear</button>
            <a class="btn btn-primary btn-sm" id="cmpGo" href="<?php echo store_e(store_url('compare.php')); ?>"><?php echo store_icon('compare', 15); ?> Compare now</a>
        </div>
    </div>
</div>

<script>
// Confirm dialogs and auto-submitting selects, without inline onclick/onsubmit (blocked by the Content Security Policy).
document.addEventListener('submit', function (e) {
    var f = e.target, b = e.submitter;
    var msg = (b && b.getAttribute('data-confirm')) || (f && f.getAttribute && f.getAttribute('data-confirm'));
    if (msg && !window.confirm(msg)) e.preventDefault();
}, true);
document.addEventListener('change', function (e) {
    if (e.target.matches && e.target.matches('[data-autosubmit]') && e.target.form) e.target.form.submit();
});

// Compare list: up to 3 cars, kept in this browser.
window.CarCompare = (function () {
    var KEY = 'cj_compare', MAX = 3;
    var base = <?php echo json_encode(store_url('compare.php')); ?>;
    var onComparePage = <?php echo json_encode(basename($_SERVER['SCRIPT_NAME']) === 'compare.php'); ?>;
    var memory = [];

    function list() {
        try { var v = JSON.parse(localStorage.getItem(KEY) || '[]'); return Array.isArray(v) ? v.slice(0, MAX) : []; }
        catch (e) { return memory.slice(); }
    }
    function save(items) {
        // Store full photo addresses so they work from any page
        memory = items.slice(0, MAX).map(function (c) {
            var img = c.img || '';
            try { if (img) img = new URL(img, location.href).href; } catch (e) {}
            return { id: c.id, title: c.title, img: img };
        });
        try { localStorage.setItem(KEY, JSON.stringify(memory)); } catch (e) {}
        render();
    }
    function has(id) { return list().some(function (c) { return c.id === id; }); }
    function remove(id) { save(list().filter(function (c) { return c.id !== id; })); }
    function add(car) {
        var items = list();
        if (items.some(function (c) { return c.id === car.id; })) return true;
        if (items.length >= MAX) { message('You can compare up to ' + MAX + ' cars. Remove one first.'); return false; }
        items.push(car); save(items); return true;
    }

    var msgTimer;
    function message(text) {
        var el = document.getElementById('cmpTrayMsg');
        if (!el) return;
        el.textContent = text;
        el.classList.add('is-warn');
        clearTimeout(msgTimer);
        msgTimer = setTimeout(function () { el.classList.remove('is-warn'); render(); }, 3500);
    }

    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

    function render() {
        var items = list();
        var ids = items.map(function (c) { return c.id; });

        document.querySelectorAll('[data-compare-id]').forEach(function (btn) {
            var on = ids.indexOf(parseInt(btn.dataset.compareId, 10)) !== -1;
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
            btn.classList.toggle('is-on', on);
            var t = btn.querySelector('.cmp-toggle-text');
            if (t) t.textContent = on ? (btn.classList.contains('icon-action') ? 'Added' : 'Added to compare') : 'Compare';
        });
        document.querySelectorAll('[data-compare-count]').forEach(function (el) {
            el.textContent = items.length;
            el.hidden = items.length === 0;
        });

        var tray = document.getElementById('cmpTray');
        if (!tray) return;
        tray.hidden = onComparePage || items.length === 0;
        document.body.classList.toggle('has-cmp-tray', !tray.hidden);

        var html = '';
        for (var i = 0; i < MAX; i++) {
            var c = items[i];
            html += c
                ? '<div class="cmp-slot">' + (c.img ? '<img src="' + esc(c.img) + '" alt="">' : '<span class="cmp-slot-ph"></span>')
                  + '<span class="cmp-slot-title">' + esc(c.title) + '</span>'
                  + '<button type="button" class="cmp-slot-x" data-compare-remove="' + c.id + '" aria-label="Remove ' + esc(c.title) + '">&times;</button></div>'
                : '<div class="cmp-slot cmp-slot-empty">Add a car</div>';
        }
        document.getElementById('cmpTrayCars').innerHTML = html;

        var msg = document.getElementById('cmpTrayMsg');
        if (!msg.classList.contains('is-warn')) {
            msg.textContent = items.length < 2 ? 'Pick at least one more car to compare.' : items.length + ' cars ready to compare';
        }
        var go = document.getElementById('cmpGo');
        go.href = base + '?ids=' + ids.join(',');
        go.classList.toggle('is-disabled', items.length < 2);
    }

    document.addEventListener('click', function (e) {
        var t = e.target.closest('[data-compare-id]');
        if (t) {
            e.preventDefault();
            var id = parseInt(t.dataset.compareId, 10);
            if (has(id)) remove(id);
            else add({ id: id, title: t.dataset.compareTitle || '', img: t.dataset.compareImg || '' });
            return;
        }
        var r = e.target.closest('[data-compare-remove]');
        if (r && !onComparePage) { e.preventDefault(); remove(parseInt(r.dataset.compareRemove, 10)); return; }
        if (r && onComparePage) { remove(parseInt(r.dataset.compareRemove, 10)); return; } // the link reloads without it
        if (e.target.closest('#cmpClear')) { save([]); return; }
        var go = e.target.closest('#cmpGo');
        if (go && go.classList.contains('is-disabled')) { e.preventDefault(); message('Pick at least 2 cars to compare.'); }
    });
    window.addEventListener('storage', function (e) { if (e.key === KEY) render(); });
    document.addEventListener('DOMContentLoaded', render);
    if (document.readyState !== 'loading') setTimeout(render, 0);

    return { list: list, set: save, add: add, remove: remove };
})();

(function () {
    var body = document.body;
    document.querySelectorAll('[data-nav-open]').forEach(function (el) {
        el.addEventListener('click', function () { body.classList.add('nav-open'); });
    });
    document.querySelectorAll('[data-nav-close]').forEach(function (el) {
        el.addEventListener('click', function () { body.classList.remove('nav-open'); });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') body.classList.remove('nav-open');
    });

    // Top bar dropdowns ("Cars" menu, account menu): open on hover with a mouse, on click/tap, and with the keyboard
    var megas = document.querySelectorAll('[data-mega]');
    function closeAll(except) {
        megas.forEach(function (m) {
            if (m === except) return;
            m.classList.remove('is-open');
            var b = m.querySelector('[data-mega-btn]'); if (b) b.setAttribute('aria-expanded', 'false');
        });
    }
    megas.forEach(function (m) {
        var btn = m.querySelector('[data-mega-btn]'), timer;
        function open() { clearTimeout(timer); closeAll(m); m.classList.add('is-open'); btn.setAttribute('aria-expanded', 'true'); }
        function close() { m.classList.remove('is-open'); btn.setAttribute('aria-expanded', 'false'); }
        btn.addEventListener('click', function (e) { e.stopPropagation(); m.classList.contains('is-open') ? close() : open(); });
        if (window.matchMedia('(hover: hover)').matches) {
            m.addEventListener('mouseenter', open);
            m.addEventListener('mouseleave', function () { timer = setTimeout(close, 180); });
        }
        m.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); btn.focus(); } });
        m.addEventListener('focusout', function (e) { if (!m.contains(e.relatedTarget)) close(); });
    });
    document.addEventListener('click', function (e) { if (!e.target.closest('[data-mega]')) closeAll(); });
})();
</script>
<script>
window.CJ_FAV = <?php
    $favUser = (int)($_SESSION['user_id'] ?? 0);
    echo json_encode([
        'loggedIn' => $favUser > 0,
        'ids'      => $favUser ? fav_ids(store_db(), $favUser) : [],
        'url'      => store_url('favourites.php'),
        'login'    => store_url('login.php'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
?>;
</script>
<script src="<?php echo store_e(store_url('assets/js/favourites.js')); ?>?v=1" defer></script>
<script src="<?php echo store_e(store_url('assets/js/vendor/motion-15.0.2.min.js')); ?>" defer></script>
<script src="<?php echo store_e(store_url('assets/js/ui.js')); ?>?v=2" defer></script>
</body>
</html>
    <?php
}

// Prints the company phone / email / address lines that are filled in.
function store_contact_lines(): void {
    if (STORE_PHONE !== '') {
        echo '<div class="contact-line">' . store_icon('phone', 16) . ' <a href="tel:' . store_e(preg_replace('/\s+/', '', STORE_PHONE)) . '">' . store_e(STORE_PHONE) . '</a></div>';
    }
    if (STORE_EMAIL !== '') {
        echo '<div class="contact-line">' . store_icon('mail', 16) . ' <a href="mailto:' . store_e(STORE_EMAIL) . '">' . store_e(STORE_EMAIL) . '</a></div>';
    }
    if (STORE_ADDRESS !== '') {
        echo '<div class="contact-line">' . store_icon('home', 16) . ' ' . store_e(STORE_ADDRESS) . '</div>';
    }
}

// ---------- Logo ----------
// Animated logo tile: a car on a road. It drives in when the page loads; on hover
// the wheels spin, the road rushes past and the headlight comes on (see .logo-mark in CSS).
function store_logo_mark(): string {
    $wheel = function (float $cx): string {
        return '<g class="lm-wheel" style="transform-origin:' . $cx . 'px 26px">'
            . '<circle cx="' . $cx . '" cy="26" r="3.6" fill="#1b1d22" stroke="#fff" stroke-width="1.3"/>'
            . '<path d="M' . $cx . ' 23.6v4.8M' . ($cx - 2.4) . ' 26h4.8" stroke="#fff" stroke-width=".9" stroke-linecap="round"/></g>';
    };
    return '<svg class="logo-mark" viewBox="3 7.5 34 31" aria-hidden="true" focusable="false">'
        . '<path class="lm-road" d="M-6 33.5H46" stroke="#fff" stroke-width="1.4" stroke-linecap="round" stroke-dasharray="5 4"/>'
        . '<g class="lm-speed" stroke="#fff" stroke-width="1.2" stroke-linecap="round"><path d="M3.5 17.5h3.5"/><path d="M3 21h3.5"/><path d="M4 24.5h2.5"/></g>'
        . '<g class="lm-car">'
        .   '<path d="M6.5 26.4V22.6c0-1.3.8-2.1 2.1-2.4l4-.9 4-4.2c.6-.6 1.3-.9 2.2-.9h6.3c.9 0 1.7.4 2.3 1l3.6 4 2.3.6c1.3.3 2.2 1.3 2.2 2.6v4z" fill="#fff"/>'
        .   '<path d="M14.6 19.2l3.1-3.3c.3-.3.7-.5 1.1-.5h1.9v3.8zM21.9 15.4h3.2c.5 0 .9.2 1.2.5l2.9 3.3h-7.3z" fill="currentColor" opacity=".9"/>'
        .   '<circle class="lm-light" cx="34" cy="22.4" r="1" fill="#ffd66b"/>'
        .   $wheel(12.8) . $wheel(28.2)
        . '</g></svg>';
}

// ---------- Product card ----------

// $match (optional, from the car finder): ['percent' => int, 'reasons' => string[]]
// A model (e.g. Lexus RX) with its banner photo, linking to its model page.
function store_model_card(array $brand, array $m): void {
    $name = $brand['name'] . ' ' . $m['name'];
    $link = store_url('cars.php?brand=' . urlencode($brand['slug']) . '&model=' . urlencode($m['slug']));
    $sub  = $m['tagline'] ?: store_label($m['body_type'] ?? '');
    ?>
    <a class="product model-card" href="<?php echo store_e($link); ?>">
        <span class="product-media">
            <?php if ($photo = ($m['photo'] ?? $m['hero_image'] ?? null)): ?>
                <img src="<?php echo store_e(store_img_src($photo)); ?>" alt="<?php echo store_e($name); ?>" loading="lazy">
            <?php else: ?>
                <span class="no-photo"><?php echo store_icon('car', 44); ?><small>Photos coming soon</small></span>
            <?php endif; ?>
            <?php if ($m['count'] > 0): ?><span class="chip chip-new"><?php echo (int)$m['count']; ?> for sale</span><?php endif; ?>
        </span>
        <span class="product-body">
            <strong class="product-title"><?php echo store_e($name); ?></strong>
            <?php if ($sub): ?><span class="product-sub"><?php echo store_e($sub); ?></span><?php endif; ?>
            <span class="model-card-cta">See specs and photos <?php echo store_icon('arrow', 15); ?></span>
        </span>
    </a>
    <?php
}

function store_car_card(array $car, ?string $img, ?array $match = null): void {
    $id    = (int)$car['car_id'];
    $title = store_car_title($car, false);
    $link  = store_url('car-details.php?id=' . $id);
    $isNew = ($car['condition'] ?? '') === 'new';
    $kicker = array_filter([
        !empty($car['year']) ? (string)(int)$car['year'] : '',
        !empty($car['condition']) ? store_label($car['condition']) : '',
        !$isNew && !empty($car['mileage']) ? number_format((int)$car['mileage']) . ' km' : '',
    ]);
    // Three quick facts: gearbox, fuel, colour
    $facts = array_filter([
        ['gear', store_label($car['transmission'] ?? '')],
        ['fuel', store_label($car['fuel_type'] ?? '')],
        ['tag',  !empty($car['color']) ? ucfirst(trim($car['color'])) : ''],
    ], fn($f) => $f[1] !== '');
    ?>
    <article class="product car-card">
        <?php store_fav_button($id); ?>
        <a class="product-media" href="<?php echo store_e($link); ?>" tabindex="-1" aria-hidden="true">
            <?php if ($img): ?>
                <img src="<?php echo store_e(store_img_src($img)); ?>" alt="" loading="lazy" style="object-position: <?php echo store_img_focus($img); ?>">
            <?php else: ?>
                <span class="no-photo"><?php echo store_icon('car', 44); ?><small>No photo yet</small></span>
            <?php endif; ?>
            <?php if (($car['status'] ?? 'available') !== 'available'): ?>
                <span class="chip chip-sold">Sold</span>
            <?php elseif (store_car_reservation($id)): ?>
                <span class="chip chip-held"><?php echo store_icon('lock', 12); ?> Reserved</span>
            <?php endif; ?>
            <?php if ($match): ?>
                <span class="match-chip"><?php echo (int)$match['percent']; ?>% match</span>
            <?php endif; ?>
        </a>
        <div class="product-body">
            <div class="car-kicker"><?php echo store_e(implode(' · ', $kicker)); ?></div>
            <h3 class="product-title"><a class="card-link" href="<?php echo store_e($link); ?>"><?php echo store_e($title); ?></a></h3>
            <div class="price-row">
                <div class="price"><?php echo store_price($car['price'] ?? 0); ?></div>
                <?php if (($car['status'] ?? 'available') === 'available' && ($mo = store_monthly_estimate((float)($car['price'] ?? 0)))): ?>
                    <div class="price-mo" title="Estimate with a <?php echo (int)store_setting('finance_deposit_pct'); ?>% deposit over <?php echo (int)store_setting('finance_term_months'); ?> months">or <?php echo store_price($mo); ?>/mo</div>
                <?php endif; ?>
            </div>
            <?php if ($facts): ?>
                <p class="car-meta"><?php echo store_e(implode(' · ', array_column($facts, 1))); ?></p>
            <?php endif; ?>
            <?php if ($match && !empty($match['reasons'])): ?>
                <ul class="match-reasons">
                    <?php foreach (array_slice($match['reasons'], 0, 3) as $reason): ?>
                        <li><?php echo store_icon('check', 14); ?> <?php echo store_e($reason); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="car-card-foot">
                <?php store_compare_button($car, $img); ?>
            </div>
        </div>
    </article>
    <?php
}

// "Compare" toggle; the script in store_footer() keeps it in sync with the compare list.
function store_compare_button(array $car, ?string $img, string $class = 'cmp-toggle'): void {
    ?>
    <button type="button" class="<?php echo store_e($class); ?>" aria-pressed="false"
            data-compare-id="<?php echo (int)$car['car_id']; ?>"
            data-compare-title="<?php echo store_e(store_car_title($car)); ?>"
            data-compare-img="<?php echo store_e($img ? store_img_src($img) : ''); ?>">
        <span class="cmp-box" aria-hidden="true"><?php echo store_icon('check', 12); ?></span>
        <span class="cmp-toggle-text">Compare</span>
    </button>
    <?php
}

function store_empty(string $icon,string $title, string $text, string $ctaHref = '', string $ctaLabel = ''): void {
    ?>
    <div class="empty-state">
        <div class="empty-icon"><?php echo store_icon($icon, 30); ?></div>
        <h3><?php echo store_e($title); ?></h3>
        <p><?php echo store_e($text); ?></p>
        <?php if ($ctaHref): ?>
            <a class="btn btn-primary" href="<?php echo store_e(store_url($ctaHref)); ?>"><?php echo store_e($ctaLabel); ?></a>
        <?php endif; ?>
    </div>
    <?php
}

// "Recently viewed" strip, filled in by assets/js/recent.js from the visitor's browser (hidden until there's something to show).
// $skip = a car_id to leave out (the car being viewed).
function store_recent_block(int $skip = 0): void {
    ?>
    <section class="recent-strip" data-recent data-recent-skip="<?php echo (int)$skip; ?>" hidden>
        <div class="section-head">
            <h2 class="section-title">Pick up where you left off</h2>
            <button type="button" class="link-btn" data-recent-clear>Clear</button>
        </div>
        <div class="recent-row" data-recent-list></div>
    </section>
    <script src="<?php echo store_e(store_url('assets/js/recent.js')); ?>?v=1" defer></script>
    <?php
}

/** Account pages: one row to switch between My orders, Test drives, Saved cars and Profile. */
function store_account_tabs(string $active): void {
    $tabs = ['orders' => ['dashboard/orders.php', 'My orders', 'box'], 'testdrives' => ['dashboard/test-drives.php', 'Test drives', 'calendar'],
             'saved' => ['favourites.php', 'Saved cars', 'heart'], 'profile' => ['dashboard/profile.php', 'Profile', 'gear']];
    echo '<nav class="acct-tabs" aria-label="My account">';
    foreach ($tabs as $k => [$href, $label, $icon]) {
        $on = $k === $active;
        echo '<a href="' . store_e(store_url($href)) . '"' . ($on ? ' class="is-active" aria-current="page"' : '') . '>' . store_icon($icon, 16) . ' ' . store_e($label) . '</a>';
    }
    echo '</nav>';
}

/** "Buy" / "Add to cart" button. A small POST form, so it carries the CSRF token and a page visit alone never changes the cart. */
function store_cart_button(int $carId, string $labelHtml, string $classes = 'btn btn-primary'): string {
    return '<form class="cart-add-form" method="post" action="' . store_e(store_url('cart/add.php')) . '">'
         . '<input type="hidden" name="type" value="car"><input type="hidden" name="id" value="' . $carId . '">'
         . '<button type="submit" class="' . store_e($classes) . '">' . $labelHtml . '</button></form>';
}

require_once __DIR__ . '/favourites.php'; // saved cars (heart buttons)
require_once __DIR__ . '/sales.php';     // finance estimates, reservations, shop settings

// Company details, editable in Admin → Settings
if (!defined('STORE_NAME')) {
    define('STORE_NAME',    store_setting('company_name') !== '' ? store_setting('company_name') : 'Car Joint');
    define('STORE_TAGLINE', store_setting('company_tagline'));
    define('STORE_PHONE',   store_setting('company_phone'));
    define('STORE_EMAIL',   store_setting('company_email'));
    define('STORE_ADDRESS', store_setting('company_address'));
}
