<?php
// 3D virtual showroom: which 3D model a car uses, and the extra options customers can pick.
// The tables create themselves the first time a showroom page loads, so no manual setup is needed.
require_once __DIR__ . '/store.php';

// Built-in 3D models (one per body shape). Every part has a named material:
// Paint, Roof, Glass, Rims, Tyres, Seats, Interior, Trim … so the showroom can recolour them.
const SHOWROOM_SHAPES = [
    'sedan'     => ['Sedan',     'assets/models/showroom/sedan.glb'],
    'hatchback' => ['Hatchback', 'assets/models/showroom/hatchback.glb'],
    'suv'       => ['SUV',       'assets/models/showroom/suv.glb'],
    'pickup'    => ['Pickup',    'assets/models/showroom/pickup.glb'],
];

// Body type (from the car or model) → built-in shape
const SHOWROOM_BODY_TO_SHAPE = [
    'sedan' => 'sedan', 'coupe' => 'sedan', 'convertible' => 'sedan',
    'hatchback' => 'hatchback', 'wagon' => 'hatchback',
    'suv' => 'suv', 'van' => 'suv',
    'truck' => 'pickup', 'pickup' => 'pickup',
];

const SHOWROOM_GROUPS = [
    'rims'  => ['Rims', 'Wheel finish'],
    'seats' => ['Upholstery', 'Seat material and colour'],
    'trim'  => ['Trim', 'Grille, window line and handle finish'],
];

// Parts the showroom can change. On an uploaded model the admin says which of its materials is which part.
const SHOWROOM_PARTS = [
    'Paint' => 'Body paint', 'Roof' => 'Roof (second colour on two-tone paint)', 'Rims' => 'Wheels / rims',
    'Seats' => 'Seats / upholstery', 'Trim' => 'Trim (chrome, grille, handles)', 'Glass' => 'Windows / glass',
];

// Default colours when a model has no colours set up in Brands & models
const SHOWROOM_DEFAULT_PAINTS = [
    ['name' => 'Pearl White', 'hex' => '#ECEEEC', 'hex2' => null],
    ['name' => 'Silver',      'hex' => '#BFC5C8', 'hex2' => null],
    ['name' => 'Graphite',    'hex' => '#4B5057', 'hex2' => null],
    ['name' => 'Black',       'hex' => '#141516', 'hex2' => null],
    ['name' => 'Red',         'hex' => '#B3121B', 'hex2' => null],
    ['name' => 'Blue',        'hex' => '#1F3F8F', 'hex2' => null],
];

function showroom_ensure_tables(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS `showroom_options` (
        `option_id`  INT(11) NOT NULL AUTO_INCREMENT,
        `grp`        ENUM('rims','seats','trim') NOT NULL,
        `name`       VARCHAR(80) NOT NULL,
        `hex`        CHAR(7) NOT NULL DEFAULT '#888888',
        `finish`     ENUM('gloss','metal','matte') NOT NULL DEFAULT 'metal',
        `price`      DECIMAL(12,2) NOT NULL DEFAULT 0,
        `sort_order` INT(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`option_id`), KEY `idx_so_grp` (`grp`, `sort_order`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS `showroom_models` (
        `model_id`   INT(11) NOT NULL,
        `shape`      VARCHAR(20) DEFAULT NULL,
        `glb_url`    VARCHAR(500) DEFAULT NULL,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`model_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Added later: which material of an uploaded 3D file is which part
    if (!$db->query("SHOW COLUMNS FROM showroom_models LIKE 'material_map'")->fetch()) {
        $db->exec("ALTER TABLE showroom_models ADD COLUMN material_map TEXT NULL AFTER glb_url");
    }
    // Added later: who made the 3D file (Creative Commons licences require a credit)
    if (!$db->query("SHOW COLUMNS FROM showroom_models LIKE 'credit_title'")->fetch()) {
        $db->exec("ALTER TABLE showroom_models
            ADD COLUMN credit_title VARCHAR(160) NULL AFTER material_map, ADD COLUMN credit_author VARCHAR(120) NULL AFTER credit_title,
            ADD COLUMN credit_url VARCHAR(500) NULL AFTER credit_author, ADD COLUMN credit_license VARCHAR(40) NULL AFTER credit_url,
            ADD COLUMN credit_changes VARCHAR(200) NULL AFTER credit_license");
    }

    if ((int)$db->query("SELECT COUNT(*) FROM showroom_options")->fetchColumn() === 0) {
        $seed = [
            ['rims', 'Silver alloy', '#C9CCD1', 'metal', 0],       ['rims', 'Gloss black', '#151617', 'gloss', 2500],
            ['rims', 'Gunmetal', '#4A4E55', 'metal', 3000],        ['rims', 'Bronze', '#8C6A3E', 'metal', 4500],
            ['seats', 'Black fabric', '#1A1A1B', 'matte', 0],      ['seats', 'Grey fabric', '#6E7177', 'matte', 0],
            ['seats', 'Black leather', '#101011', 'gloss', 6000],  ['seats', 'Tan leather', '#9A6235', 'gloss', 7500],
            ['seats', 'Red leather', '#7A1218', 'gloss', 8000],
            ['trim', 'Chrome', '#D9DADC', 'metal', 0],             ['trim', 'Gloss black', '#111112', 'gloss', 1500],
            ['trim', 'Satin silver', '#9EA3A8', 'matte', 1200],
        ];
        $stmt = $db->prepare("INSERT INTO showroom_options (grp, name, hex, finish, price, sort_order) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($seed as $i => $row) $stmt->execute([...$row, $i]);
    }
}

function showroom_options(PDO $db): array {
    $out = array_fill_keys(array_keys(SHOWROOM_GROUPS), []);
    try {
        showroom_ensure_tables($db);
        foreach ($db->query("SELECT option_id, grp, name, hex, finish, price, sort_order FROM showroom_options ORDER BY grp, sort_order, option_id") as $o) {
            $o['option_id'] = (int)$o['option_id'];
            $o['price'] = (float)$o['price'];
            $out[$o['grp']][] = $o;
        }
    } catch (Exception $e) {}
    return $out;
}

// Settings for one model: ['shape' => …, 'glb_url' => …] (may be empty)
function showroom_model_settings(PDO $db, int $modelId): array {
    if ($modelId <= 0) return [];
    try {
        showroom_ensure_tables($db);
        $stmt = $db->prepare("SELECT shape, glb_url, material_map, credit_title, credit_author, credit_url, credit_license, credit_changes
                              FROM showroom_models WHERE model_id = :m");
        $stmt->execute([':m' => $modelId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        return [];
    }
}

// Links to the Creative Commons licence texts
const SHOWROOM_LICENSES = [
    'CC BY 4.0'       => 'https://creativecommons.org/licenses/by/4.0/',
    'CC BY-NC-SA 4.0' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
];

// One-line credit for an uploaded 3D file: “Title” by Author, licence, and what we changed.
function showroom_credit_html(array $s): string {
    if (empty($s['glb_url']) || empty($s['credit_title'])) return '';
    $title = '“' . store_e($s['credit_title']) . '”';
    if (!empty($s['credit_url'])) {
        $title = '<a href="' . store_e($s['credit_url']) . '" target="_blank" rel="noopener">' . $title . '</a>';
    }
    $html = '3D model: ' . $title;
    if (!empty($s['credit_author'])) $html .= ' by ' . store_e($s['credit_author']);
    if (!empty($s['credit_license'])) {
        $lic = store_e($s['credit_license']);
        $url = SHOWROOM_LICENSES[$s['credit_license']] ?? '';
        $html .= ', ' . ($url ? '<a href="' . store_e($url) . '" target="_blank" rel="noopener">' . $lic . '</a>' : $lic);
    }
    if (!empty($s['credit_changes'])) $html .= ' (' . store_e($s['credit_changes']) . ')';
    return $html . '.';
}

// Every credited 3D file, for the About page
function showroom_all_credits(PDO $db): array {
    try {
        showroom_ensure_tables($db);
        return $db->query("SELECT b.name AS brand, m.name AS model, s.glb_url, s.credit_title, s.credit_author, s.credit_url, s.credit_license, s.credit_changes
                           FROM showroom_models s
                           JOIN car_models m ON m.model_id = s.model_id
                           JOIN car_brands b ON b.brand_id = m.brand_id
                           WHERE s.glb_url IS NOT NULL AND s.credit_title IS NOT NULL
                           ORDER BY b.sort_order, b.name, m.sort_order, m.name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// Which built-in shape to use: the admin's choice for the model, otherwise from the body type
function showroom_shape(?string $bodyType, array $settings = []): string {
    if (!empty($settings['shape']) && isset(SHOWROOM_SHAPES[$settings['shape']])) return $settings['shape'];
    return SHOWROOM_BODY_TO_SHAPE[strtolower((string)$bodyType)] ?? 'sedan';
}

// URL of the 3D file: an uploaded model if there is one, otherwise the built-in shape
function showroom_model_src(?string $bodyType, array $settings = []): string {
    if (!empty($settings['glb_url'])) return store_model_url($settings['glb_url']);
    return store_model_url(SHOWROOM_SHAPES[showroom_shape($bodyType, $settings)][1]);
}

// Paint choices: the model's colours (set up in Brands & models), or a default set
function showroom_paints(PDO $db, int $modelId, ?string $carColour = null): array {
    $paints = [];
    foreach (store_model_colors($db, $modelId) as $c) $paints[] = ['name' => $c['name'], 'hex' => $c['hex'], 'hex2' => $c['hex2'] ?: null];
    if (!$paints) $paints = SHOWROOM_DEFAULT_PAINTS;
    // Put the car's own colour first so the showroom opens on the real car
    if ($carColour) {
        foreach ($paints as $i => $p) {
            if (store_color_matches($carColour, $p['name'])) {
                array_unshift($paints, $p);
                unset($paints[$i + 1]);
                return array_values($paints);
            }
        }
    }
    return $paints;
}

// Material names inside a .glb file (read from its JSON header), in file order
function showroom_glb_materials(string $file): array {
    $fh = @fopen($file, 'rb');
    if (!$fh) return [];
    $head = fread($fh, 20);
    if (strlen($head) < 20 || substr($head, 0, 4) !== 'glTF') { fclose($fh); return []; }
    $chunk = unpack('Vlen/Vtype', substr($head, 12, 8));
    if ($chunk['type'] !== 0x4E4F534A || $chunk['len'] <= 0 || $chunk['len'] > 50 * 1024 * 1024) { fclose($fh); return []; }
    $json = json_decode((string)fread($fh, $chunk['len']), true);
    fclose($fh);
    $names = [];
    foreach (($json['materials'] ?? []) as $i => $m) {
        $name = trim((string)($m['name'] ?? ''));
        $names[] = $name !== '' ? $name : 'Material ' . ($i + 1);
    }
    return array_values(array_unique($names));
}

// Best guess of which part a material is, from its name
function showroom_guess_part(string $material): string {
    $n = strtolower($material);
    $rules = [
        'Glass' => ['glass', 'window', 'windscreen', 'windshield'],
        'Rims'  => ['rim', 'wheel', 'alloy', 'disc', 'hub'],
        'Seats' => ['seat', 'leather', 'upholster', 'fabric', 'cloth'],
        'Roof'  => ['roof'],
        'Trim'  => ['chrome', 'trim', 'grill', 'handle'],
        'Paint' => ['paint', 'body', 'carpaint', 'car_paint', 'exterior'],
    ];
    foreach ($rules as $part => $words) foreach ($words as $w) if (strpos($n, $w) !== false) return $part;
    return '';
}

// Saved mapping {material name: part}, or [] for the built-in models (their materials already use the part names)
function showroom_material_map(array $settings): array {
    if (empty($settings['glb_url']) || empty($settings['material_map'])) return [];
    $map = json_decode((string)$settings['material_map'], true);
    return is_array($map) ? array_filter($map, fn($p) => isset(SHOWROOM_PARTS[$p])) : [];
}
