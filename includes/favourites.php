<?php
// Saved cars ("favourites"). Logged-in customers' saves are stored in the database so they
// follow them to any device; guests' saves are kept in the browser by assets/js/favourites.js.
require_once __DIR__ . '/store.php';

const FAV_MAX = 50;

function fav_ensure_table(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db->exec("CREATE TABLE IF NOT EXISTS `favourites` (
        `user_id` INT(11) NOT NULL, `car_id` INT(11) NOT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`user_id`, `car_id`), KEY `idx_fav_car` (`car_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Car IDs a user saved, newest first. */
function fav_ids(PDO $db, int $userId): array {
    try {
        fav_ensure_table($db);
        $stmt = $db->prepare("SELECT car_id FROM favourites WHERE user_id = :u ORDER BY created_at DESC, car_id DESC LIMIT " . FAV_MAX);
        $stmt->execute([':u' => $userId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) {
        return [];
    }
}

/** Save or unsave cars for a user. Only approved cars can be saved. */
function fav_set(PDO $db, int $userId, array $carIds, bool $on): void {
    fav_ensure_table($db);
    $carIds = array_values(array_filter(array_unique(array_map('intval', $carIds))));
    if (!$carIds) return;
    if (!$on) {
        $in = implode(',', array_fill(0, count($carIds), '?'));
        $db->prepare("DELETE FROM favourites WHERE user_id = ? AND car_id IN ($in)")->execute(array_merge([$userId], $carIds));
        return;
    }
    $room = FAV_MAX - count(fav_ids($db, $userId));
    if ($room <= 0) return;
    $stmt = $db->prepare("INSERT IGNORE INTO favourites (user_id, car_id)
                          SELECT :u, c.car_id FROM cars c WHERE c.car_id = :c AND c.approval_status = 'approved'");
    foreach (array_slice($carIds, 0, $room) as $cid) $stmt->execute([':u' => $userId, ':c' => $cid]);
}

/** Heart button. $big = the labelled "Save" button on a car's page. */
function store_fav_button(int $carId, bool|string $variant = false): void {
    // false = heart on a card · true = labelled "Save" button · 'action' = icon with label underneath
    $variant = $variant === true ? 'big' : ($variant ?: 'icon');
    $cls = ['big' => 'btn btn-secondary btn-block fav-btn fav-btn-big', 'action' => 'fav-btn icon-action', 'icon' => 'fav-btn fav-btn-icon'][$variant];
    $size = $variant === 'icon' ? 20 : ($variant === 'action' ? 22 : 18);
    ?>
    <button type="button" class="<?php echo $cls; ?>" data-fav="<?php echo $carId; ?>" aria-pressed="false" aria-label="Save this car" title="Save this car">
        <svg class="fav-heart" viewBox="0 0 24 24" width="<?php echo $size; ?>" height="<?php echo $size; ?>" aria-hidden="true"><path d="M12 20.5s-7.5-4.6-9.3-9.3C1.4 7.9 3.6 4.5 7 4.5c2 0 3.6 1.1 5 3 1.4-1.9 3-3 5-3 3.4 0 5.6 3.4 4.3 6.7-1.8 4.7-9.3 9.3-9.3 9.3z"/></svg>
        <?php if ($variant !== 'icon'): ?><span data-fav-label>Save</span><?php endif; ?>
    </button>
    <?php
}
