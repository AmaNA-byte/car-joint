<?php
// Carvana-style buying helpers: shop settings, finance estimates and 48-hour reservations.
require_once __DIR__ . '/store.php';

// ---------- Settings (Admin → Settings) ----------
const STORE_SETTING_DEFAULTS = [
    'finance_enabled' => '1', 'finance_apr' => '28', 'finance_deposit_pct' => '20',
    'finance_term_months' => '48', 'finance_terms' => '12,24,36,48,60',
    'reserve_hours' => '48', 'return_days' => '7',
    'company_name' => 'Car Joint', 'company_tagline' => 'Quality cars, sold direct',
    'company_phone' => '', 'company_email' => '', 'company_address' => '',
    'cash_enabled' => '1',
];

function store_setting(string $key): string {
    static $all = null;
    if ($all === null) {
        $all = STORE_SETTING_DEFAULTS;
        try {
            foreach (store_db()->query("SELECT setting_key, setting_value FROM site_settings") as $r) $all[$r['setting_key']] = (string)$r['setting_value'];
        } catch (Exception $e) {}
    }
    return $all[$key] ?? '';
}

// ---------- Finance ----------
function store_finance_enabled(): bool { return store_setting('finance_enabled') === '1'; }

/** Monthly payment for a price, deposit (%), yearly rate (%) and term (months). */
function store_monthly_payment(float $price, float $depositPct, float $apr, int $months): float {
    $loan = max(0, $price * (1 - $depositPct / 100));
    if ($months <= 0) return 0;
    $r = $apr / 100 / 12;
    return $r > 0 ? $loan * $r / (1 - pow(1 + $r, -$months)) : $loan / $months;
}

/** "From ₵X/month" estimate with the shop's default deposit, rate and term (null when finance is off). */
function store_monthly_estimate(float $price): ?float {
    if (!store_finance_enabled() || $price <= 0) return null;
    return round(store_monthly_payment($price, (float)store_setting('finance_deposit_pct'), (float)store_setting('finance_apr'), (int)store_setting('finance_term_months')));
}

function store_finance_terms(): array {
    $t = array_values(array_filter(array_map('intval', explode(',', store_setting('finance_terms'))), fn($m) => $m >= 6 && $m <= 96));
    return $t ?: [12, 24, 36, 48, 60];
}

// ---------- Reservations (free hold) ----------
/** Active (not expired) reservations by car: [car_id => row]. */
function store_active_reservations(): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    try {
        foreach (store_db()->query("SELECT reservation_id, car_id, user_id, expires_at FROM reservations WHERE status = 'active' AND expires_at > NOW()") as $r) {
            $map[(int)$r['car_id']] = $r;
        }
    } catch (Exception $e) {}
    return $map;
}

/** The active reservation on a car, or null. */
function store_car_reservation(int $carId): ?array {
    return store_active_reservations()[$carId] ?? null;
}

/** True if someone other than $userId is holding the car. */
function store_car_held_by_other(int $carId, int $userId): bool {
    $r = store_car_reservation($carId);
    return $r !== null && (int)$r['user_id'] !== $userId;
}

/** "1 day 3 hours" / "5 hours" / "40 minutes" left. */
function store_time_left(string $until): string {
    $s = max(0, strtotime($until) - time());
    $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60);
    if ($d) return $d . ' day' . ($d > 1 ? 's' : '') . ($h ? ' ' . $h . ' hour' . ($h > 1 ? 's' : '') : '');
    if ($h) return $h . ' hour' . ($h > 1 ? 's' : '');
    return max(1, $m) . ' minute' . ($m > 1 ? 's' : '');
}

// ---------- Money-back guarantee ----------
/**
 * Can this order still be returned? The window starts on the handover date
 * (pickup/delivery date chosen at checkout) and lasts return_days.
 * Returns ['state' => 'open'|'not_yet'|'closed'|'n/a', 'from' => 'Y-m-d', 'until' => 'Y-m-d'].
 */
function store_return_window(array $order): array {
    $days = (int)store_setting('return_days');
    if ($days <= 0 || !in_array($order['order_status'] ?? '', ['paid', 'processing', 'shipped', 'delivered'], true)) {
        return ['state' => 'n/a', 'from' => '', 'until' => ''];
    }
    $from  = !empty($order['delivery_date']) ? $order['delivery_date'] : date('Y-m-d', strtotime((string)$order['created_at']));
    $until = date('Y-m-d', strtotime($from . " +$days days"));
    $today = date('Y-m-d');
    $state = $today < $from ? 'not_yet' : ($today <= $until ? 'open' : 'closed');
    return ['state' => $state, 'from' => $from, 'until' => $until];
}

// ---------- Order status rules ----------
const UNPAID_ORDER_HOURS = 24;   // unpaid checkouts are cancelled after this, and their cars go back on sale

/** Which status an admin may move an order to next. Anything else is refused. */
const ORDER_NEXT_STATUS = [
    'pending_payment' => ['cancelled'],
    'pending'         => ['paid', 'cancelled'],   // cash at handover: mark paid when the cash is received
    'paid'            => ['processing', 'refunded'],
    'processing'      => ['shipped', 'refunded'],
    'shipped'         => ['delivered'],
    'delivered'       => ['refunded'],   // money-back return
];
const ORDER_STATUS_LABELS = [
    'paid'       => 'Paid (cash received)',
    'processing' => 'Processing (preparing the car)',
    'shipped'    => 'Shipped / handed over',
    'delivered'  => 'Delivered (customer has the car)',
    'cancelled'  => 'Cancelled',
    'refunded'   => 'Refunded (car returned or money paid back)',
];

/** Puts the cars of a cancelled/refunded order back on sale. */
function store_release_order_cars(PDO $db, int $orderId): void {
    $db->prepare("UPDATE cars c JOIN order_items oi ON oi.item_type = 'car' AND oi.item_id = c.car_id
                  SET c.status = 'available'
                  WHERE oi.order_id = :id AND c.status = 'sold'")->execute([':id' => $orderId]);
}

/** Cancels checkouts left unpaid for UNPAID_ORDER_HOURS and frees their cars. Runs at most once per request. */
function store_expire_unpaid_orders(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $ids = $db->query("SELECT order_id FROM orders WHERE order_status = 'pending_payment'
                           AND created_at < NOW() - INTERVAL " . (int)UNPAID_ORDER_HOURS . " HOUR")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $db->prepare("UPDATE orders SET order_status = 'cancelled', updated_at = NOW() WHERE order_id = :id AND order_status = 'pending_payment'")
               ->execute([':id' => $id]);
            store_release_order_cars($db, (int)$id);
        }
    } catch (Exception $e) {
        error_log('expire unpaid orders: ' . $e->getMessage());
    }
}

// ---------- Paying cash at handover ----------
const CASH_OPEN_ORDER_LIMIT = 2;   // unpaid cash orders a customer can have at once (each one reserves a car)

function store_cash_enabled(): bool { return store_setting('cash_enabled') === '1'; }

/** True for a cash order that is still waiting for the cash. */
function store_is_cash_due(array $order): bool {
    return ($order['payment_method'] ?? '') === 'cash' && ($order['order_status'] ?? '') === 'pending';
}

/** Status badge that says "Pay cash at handover" for unpaid cash orders. */
function store_order_badge(array $order): string {
    return store_is_cash_due($order) ? '<span class="badge badge-warn">Pay cash at handover</span>' : store_status_badge($order['order_status'] ?? '');
}
