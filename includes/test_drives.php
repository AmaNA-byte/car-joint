<?php
// Test drive booking rules, shared by the booking page, the customer account and the admin.
require_once __DIR__ . '/store.php';

// Showroom opening hours for test drives. Change these to suit the business.
const TD_TIMEZONE     = 'Africa/Accra';
const TD_OPEN_DAYS    = [1, 2, 3, 4, 5, 6];   // ISO weekdays: 1 = Monday ... 7 = Sunday (closed)
const TD_FIRST_SLOT   = 9;                    // 9:00
const TD_LAST_SLOT    = 16;                   // last slot starts at 16:00
const TD_DAYS_AHEAD   = 21;                   // how far ahead people can book
const TD_ACTIVE       = ['pending', 'confirmed'];
const TD_STATUSES     = ['pending' => 'Pending', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
const TD_LOCATIONS    = ['showroom' => 'At our showroom', 'home' => 'At my home or office'];

function td_now(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone(TD_TIMEZONE));
}

// All slot start times, e.g. ["09:00", "10:00", ...]
function td_slots(): array {
    $slots = [];
    for ($h = TD_FIRST_SLOT; $h <= TD_LAST_SLOT; $h++) $slots[] = sprintf('%02d:00', $h);
    return $slots;
}

// Bookable dates (Y-m-d => DateTimeImmutable), starting today.
function td_dates(): array {
    $dates = [];
    $day = td_now()->setTime(0, 0);
    for ($i = 0; $i <= TD_DAYS_AHEAD; $i++) {
        $d = $day->modify("+{$i} day");
        if (in_array((int)$d->format('N'), TD_OPEN_DAYS, true)) $dates[$d->format('Y-m-d')] = $d;
    }
    // Drop today if every slot has already passed
    $today = td_now()->format('Y-m-d');
    if (isset($dates[$today]) && empty(td_open_slots_for_today())) unset($dates[$today]);
    return $dates;
}

// Slots that are still in the future today (needs at least 1 hour notice).
function td_open_slots_for_today(): array {
    $cutoff = td_now()->modify('+1 hour')->format('H:i');
    return array_values(array_filter(td_slots(), fn($s) => $s > $cutoff));
}

// Slots that can't be booked for a car on a date (already taken or in the past).
function td_unavailable_slots(PDO $db, int $carId, string $date): array {
    $taken = [];
    $stmt = $db->prepare("
        SELECT DATE_FORMAT(drive_time, '%H:%i') FROM test_drives
        WHERE car_id = :car AND drive_date = :d AND status IN ('pending', 'confirmed')
    ");
    $stmt->execute([':car' => $carId, ':d' => $date]);
    $taken = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if ($date === td_now()->format('Y-m-d')) {
        $open = td_open_slots_for_today();
        foreach (td_slots() as $s) if (!in_array($s, $open, true)) $taken[] = $s;
    }
    return array_values(array_unique($taken));
}

function td_ref(int $bookingId): string {
    return 'TD-' . str_pad((string)$bookingId, 5, '0', STR_PAD_LEFT);
}

function td_when(string $date, string $time): string {
    return date('D j M Y', strtotime($date)) . ' at ' . date('g:i a', strtotime($time));
}

function td_status_badge(string $status): string {
    $tone = ['pending' => 'badge-warn', 'confirmed' => 'badge-ok', 'completed' => 'badge-info', 'cancelled' => 'badge-danger'][$status] ?? '';
    return '<span class="badge ' . $tone . '">' . store_e(TD_STATUSES[$status] ?? $status) . '</span>';
}
