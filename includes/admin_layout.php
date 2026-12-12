<?php
// Admin layout: same look as the shop, with the admin menu in the sidebar.
require_once __DIR__ . '/store.php';

function admin_header(string $title, string $active = ''): void {
    if (function_exists('store_expire_unpaid_orders')) store_expire_unpaid_orders(store_db());
    $firstName = $_SESSION['first_name'] ?? '';
    $lastName  = $_SESSION['last_name'] ?? '';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo store_e($title); ?> · <?php echo store_e(STORE_NAME); ?> Admin</title>
    <link rel="preload" href="<?php echo store_e(store_url('assets/fonts/poppins-latin-400-normal.woff2')); ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?php echo store_e(store_url('assets/fonts/poppins-latin-600-normal.woff2')); ?>" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/poppins.css')); ?>?v=1">
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/store.css')); ?>?v=48">
    <link rel="stylesheet" href="<?php echo store_e(store_url('assets/css/admin-glass.css')); ?>?v=12">
</head>
<body class="admin">

<aside class="sidebar" id="sidebar" aria-label="Admin navigation">
    <div class="sidebar-top">
        <a class="brand" href="<?php echo store_e(store_url('admin/dashboard.php')); ?>">
            <span class="brand-mark"><?php echo store_logo_mark(); ?></span>
            <span class="brand-text"><?php echo store_e(STORE_NAME); ?><small>Admin panel</small></span>
        </a>
        <button class="icon-btn sidebar-close" type="button" data-nav-close aria-label="Close menu"><?php echo store_icon('close'); ?></button>
    </div>

    <a class="btn btn-primary side-cta" href="<?php echo store_e(store_url('admin/add-car.php')); ?>"><?php echo store_icon('plus', 16); ?> Add a car</a>

    <nav class="side-nav">
        <?php
        $tdPending = $msgNew = $ordersToShip = $tiNew = $holds = 0;
        try {
            $adb = store_db();
            $tdPending = (int)$adb->query("SELECT COUNT(*) FROM test_drives WHERE status = 'pending' AND drive_date >= CURDATE()")->fetchColumn();
            $ordersToShip = (int)$adb->query("SELECT COUNT(*) FROM orders WHERE order_status IN ('paid','processing','pending')")->fetchColumn();
            $msgNew = (int)$adb->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'new'")->fetchColumn();
            $tiNew  = (int)$adb->query("SELECT COUNT(*) FROM trade_ins WHERE status = 'new'")->fetchColumn();
            $holds  = (int)$adb->query("SELECT COUNT(*) FROM reservations WHERE status = 'active' AND expires_at > NOW()")->fetchColumn();
        } catch (Exception $e) {}
        $badge = fn(int $n) => $n ? '<span class="nav-badge">' . $n . '</span>' : '';
        ?>
        <div class="nav-group">
            <?php echo store_nav_link('admin/dashboard.php', 'Dashboard', 'home', 'dashboard', $active); ?>
        </div>
        <div class="nav-group">
            <div class="nav-label">Sales</div>
            <?php
            echo store_nav_link('admin/orders.php', 'Orders', 'box', 'orders', $active, $badge($ordersToShip));
            echo store_nav_link('admin/test-drives.php', 'Test drives', 'calendar', 'testdrives', $active, $badge($tdPending));
            echo store_nav_link('admin/reservations.php', 'Reservations', 'lock', 'reservations', $active, $badge($holds));
            echo store_nav_link('admin/trade-ins.php', 'Trade-ins', 'compare', 'tradeins', $active, $badge($tiNew));
            echo store_nav_link('admin/messages.php', 'Messages', 'mail', 'messages', $active, $badge($msgNew));
            echo store_nav_link('admin/users.php', 'Customers', 'user', 'users', $active);
            echo store_nav_link('admin/reports.php', 'Reports', 'grid', 'reports', $active);
            ?>
        </div>
        <div class="nav-group">
            <div class="nav-label">Catalogue</div>
            <?php
            echo store_nav_link('admin/cars.php', 'Cars', 'car', 'cars', $active);
            echo store_nav_link('admin/brands.php', 'Brands & models', 'tag', 'brands', $active);
            echo store_nav_link('admin/showroom.php', '3D showroom', 'gauge', 'showroom', $active);
            ?>
        </div>
        <div class="nav-group">
            <div class="nav-label">Security & settings</div>
            <?php
            echo store_nav_link('admin/two-factor.php', 'Two-step login', 'lock', 'twofactor', $active);
            echo store_nav_link('admin/audit-log.php', 'Audit log', 'shield', 'audit', $active);
            echo store_nav_link('admin/settings.php', 'Settings', 'gear', 'settings', $active);
            ?>
        </div>
        <div class="nav-group">
            <?php echo store_nav_link('index.php', 'View shop', 'store', 'shop', $active); ?>
        </div>
    </nav>

    <div class="side-user">
        <div class="user-chip">
            <span class="avatar"><?php echo store_e(strtoupper(substr($firstName, 0, 1) . substr($lastName, 0, 1)) ?: 'A'); ?></span>
            <span class="user-meta">
                <strong><?php echo store_e(trim($firstName . ' ' . $lastName) ?: 'Admin'); ?></strong>
                <small>Administrator</small>
            </span>
            <a class="icon-btn" href="<?php echo store_e(store_url('logout.php')); ?>" title="Log out" aria-label="Log out"><?php echo store_icon('logout'); ?></a>
        </div>
    </div>
</aside>
<div class="sidebar-backdrop" data-nav-close></div>

<div class="shell">
    <header class="mobilebar">
        <button class="icon-btn" type="button" data-nav-open aria-label="Open menu"><?php echo store_icon('menu', 22); ?></button>
        <a class="brand brand-sm" href="<?php echo store_e(store_url('admin/dashboard.php')); ?>">
            <span class="brand-mark"><?php echo store_logo_mark(); ?></span>
            <span class="brand-text">Admin</span>
        </a>
        <a class="icon-btn" href="<?php echo store_e(store_url('admin/add-car.php')); ?>" aria-label="Add a car"><?php echo store_icon('plus', 22); ?></a>
    </header>

    <main class="content">
    <?php
}

function admin_footer(): void {
    ?>
    </main>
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
})();
</script>
</body>
</html>
    <?php
}

// ---------- Car form helpers (used by add-car and edit-car) ----------

const ADMIN_CONDITIONS    = ['new' => 'New', 'used' => 'Used', 'refurbished' => 'Refurbished'];
const ADMIN_TRANSMISSIONS = ['automatic' => 'Automatic', 'manual' => 'Manual', 'semi-automatic' => 'Semi-automatic'];
const ADMIN_FUELS         = ['petrol' => 'Petrol', 'diesel' => 'Diesel', 'electric' => 'Electric', 'hybrid' => 'Hybrid'];
const ADMIN_STATUSES      = ['available' => 'For sale', 'sold' => 'Sold', 'removed' => 'Hidden'];

function admin_options(array $options, string $current): string {
    $html = '';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . store_e($value) . '"' . ($current === (string)$value ? ' selected' : '') . '>' . store_e($label) . '</option>';
    }
    return $html;
}

// Reads and validates the car form. Returns [$data, $errors].
// ---------- Catalogue details for a version (used by Add a car and Edit car) ----------
/** The details of a catalogue version, copied from a car of the same version (or worked out from its spec sheet). */
function admin_version_details(PDO $db, array $model, array $version, ?int $exceptCarId = null): array {
    $stmt = $db->prepare("SELECT car_id, trim_level, body_type, transmission, fuel_type, engine_size, doors FROM cars
                          WHERE version_id = :v AND car_id <> :ex ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([':v' => (int)$version['version_id'], ':ex' => (int)$exceptCarId]);
    if ($sib = $stmt->fetch(PDO::FETCH_ASSOC)) return $sib;

    // No car of this version yet: read the spec sheet
    $specs = json_decode((string)$version['specs'], true) ?: [];
    $find = function (array $labels) use ($specs): string {
        foreach ($specs as $rows) foreach ((array)$rows as $r) {
            if (is_array($r) && in_array(strtolower((string)$r[0]), $labels, true)) return (string)$r[1];
        }
        return '';
    };
    $engine = $find(['engine']); $fuelTxt = strtolower($engine . ' ' . $find(['fuel', 'fuel type']));
    $fuel = strpos($fuelTxt, 'electric (no petrol') !== false || ($fuelTxt !== '' && strpos($fuelTxt, 'petrol') === false && strpos($fuelTxt, 'diesel') === false && strpos($fuelTxt, 'electric') !== false) ? 'electric'
          : (strpos($fuelTxt, 'hybrid') !== false ? 'hybrid' : (strpos($fuelTxt, 'diesel') !== false ? 'diesel' : 'petrol'));
    $gear = strpos(strtolower($find(['gearbox', 'transmission'])), 'manual') !== false ? 'manual' : 'automatic';
    $size = preg_match('/(\d\.\d)\s*L/i', $engine, $m) ? $m[1] . 'L' : ($fuel === 'electric' ? 'Electric' : '');
    $body = $model['body_type'] ?: 'sedan';
    $doors = (int)preg_replace('/\D/', '', $find(['doors'])) ?: ($body === 'sedan' || $body === 'truck' ? 4 : 5);
    $trim = trim(preg_replace('/^' . preg_quote($model['name'], '/') . '\s*/i', '', $version['name']));
    return ['car_id' => null, 'trim_level' => $trim, 'body_type' => $body, 'transmission' => $gear, 'fuel_type' => $fuel, 'engine_size' => $size, 'doors' => $doors];
}

function admin_read_car_form(array $post, PDO $db): array {
    $d = [
        'model_id'     => (int)($post['model_id'] ?? 0),
        'brand'        => '',
        'model'        => '',
        'trim_level'   => trim($post['trim_level'] ?? ''),
        'version_id'   => (int)($post['version_id'] ?? 0) ?: null,
        'extra_specs'  => null,
        'year'         => (int)($post['year'] ?? 0),
        'price'        => (float)($post['price'] ?? 0),
        'mileage'      => ($post['mileage'] ?? '') === '' ? null : max(0, (int)$post['mileage']),
        'doors'        => ($post['doors'] ?? '') === '' ? null : max(0, (int)$post['doors']),
        'condition'    => $post['condition'] ?? 'used',
        'body_type'    => $post['body_type'] ?? 'sedan',
        'transmission' => $post['transmission'] ?? 'automatic',
        'fuel_type'    => $post['fuel_type'] ?? 'petrol',
        'color'        => trim($post['color'] ?? ''),
        'engine_size'  => trim($post['engine_size'] ?? ''),
        'description'  => trim($post['description'] ?? ''),
        'status'       => $post['status'] ?? 'available',
    ];

    $errors = [];
    // Look up the brand and model names for the chosen model
    $stmt = $db->prepare("SELECT m.name AS model, b.name AS brand FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id WHERE m.model_id = :id");
    $stmt->execute([':id' => $d['model_id']]);
    if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $d['brand'] = $row['brand'];
        $d['model'] = $row['model'];
    } else {
        $errors[] = 'Choose a brand and model.';
    }
    if (mb_strlen($d['trim_level']) > 80) $errors[] = 'Trim is too long (80 characters max).';

    // Version must belong to the chosen model
    if ($d['version_id']) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM model_versions WHERE version_id = :v AND model_id = :m");
        $stmt->execute([':v' => $d['version_id'], ':m' => $d['model_id']]);
        if (!(int)$stmt->fetchColumn()) $d['version_id'] = null;
    }

    // Extra specs for this car (one "Label: Value" per line per group)
    $extra = [];
    $hasExtra = false;
    foreach (STORE_SPEC_GROUPS as $g => $_) {
        $extra[$g] = parse_spec_lines((string)($post['extra_' . $g] ?? ''));
        if ($extra[$g]) $hasExtra = true;
    }
    $d['extra_specs'] = $hasExtra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null;
    if ($d['year'] < 1900 || $d['year'] > (int)date('Y') + 1) $errors[] = 'Enter a valid year.';
    if ($d['price'] <= 0) $errors[] = 'Price must be greater than zero.';
    if (!isset(ADMIN_CONDITIONS[$d['condition']]))       $errors[] = 'Choose a valid condition.';
    if (!isset(STORE_BODY_TYPES[$d['body_type']]))       $errors[] = 'Choose a valid body type.';
    if (!isset(ADMIN_TRANSMISSIONS[$d['transmission']])) $errors[] = 'Choose a valid transmission.';
    if (!isset(ADMIN_FUELS[$d['fuel_type']]))            $errors[] = 'Choose a valid fuel type.';
    if (!isset(ADMIN_STATUSES[$d['status']]))            $errors[] = 'Choose a valid status.';

    return [$d, $errors];
}

// Saves uploaded photos from the "photos[]" field. Returns number saved.
function admin_save_uploaded_photos(PDO $db, int $carId, bool $hasPrimary, int $startOrder = 0): int {
    if (empty($_FILES['photos']['name'][0])) return 0;

    $dir = __DIR__ . '/../uploads/cars/';
    if (!is_dir($dir)) mkdir($dir, 0775, true);

    $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $saved = 0;

    foreach ($_FILES['photos']['tmp_name'] as $i => $tmp) {
        if (($_FILES['photos']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
        if ($_FILES['photos']['size'][$i] > 5 * 1024 * 1024) continue;

        $ext = strtolower(pathinfo($_FILES['photos']['name'][$i], PATHINFO_EXTENSION));
        if (!isset($allowed[$ext])) continue;
        if (@getimagesize($tmp) === false) continue; // not a real image

        $name = 'car_' . $carId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (move_uploaded_file($tmp, $dir . $name)) {
            store_save_car_image($db, $carId, 'uploads/cars/' . $name, !$hasPrimary && $saved === 0, $startOrder + $saved);
            $saved++;
        }
    }
    return $saved;
}

// "13 Dec 2025, 09:28", or "Today, 09:28" / "Yesterday, 09:28"
function admin_date(?string $dt, bool $withTime = true): string {
    if (!$dt) return '';
    $t = strtotime($dt);
    if (!$t) return (string)$dt;
    $day = date('Y-m-d', $t);
    $label = $day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date(date('Y', $t) === date('Y') ? 'j M' : 'j M Y', $t));
    return $label . ($withTime ? ', ' . date('H:i', $t) : '');
}

// Simple bar chart. $rows = [[label, value, value shown], …]
function admin_bar_chart(array $rows, string $empty = 'No data yet.'): void {
    $max = max(array_merge([0], array_map(fn($r) => (float)$r[1], $rows)));
    if (!$rows || $max <= 0) { echo '<p class="muted">' . store_e($empty) . '</p>'; return; }
    echo '<div class="bar-chart" role="img" aria-label="' . store_e(implode(', ', array_map(fn($r) => $r[0] . ': ' . strip_tags($r[2]), $rows))) . '">';
    foreach ($rows as [$label, $value, $shown]) {
        $pct = max(2, round((float)$value / $max * 100));
        echo '<div class="bar-col"><span class="bar-val">' . $shown . '</span><span class="bar" style="--h:' . $pct . '%"></span><span class="bar-label">' . store_e($label) . '</span></div>';
    }
    echo '</div>';
}

// Horizontal bars for a ranked list. $rows = [[label, value, value shown], …]
function admin_hbars(array $rows, string $empty = 'No data yet.'): void {
    $max = max(array_merge([0], array_map(fn($r) => (float)$r[1], $rows)));
    if (!$rows || $max <= 0) { echo '<p class="muted">' . store_e($empty) . '</p>'; return; }
    echo '<ul class="hbars">';
    foreach ($rows as [$label, $value, $shown]) {
        echo '<li><span class="hbar-label">' . store_e($label) . '</span><span class="hbar"><i style="width:' . max(2, round((float)$value / $max * 100)) . '%"></i></span><span class="hbar-val">' . $shown . '</span></li>';
    }
    echo '</ul>';
}

