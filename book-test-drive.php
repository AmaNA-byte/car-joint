<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Book a test drive: 5-step wizard (category → car → location → details → date & time).
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/test_drives.php';
require_once __DIR__ . '/includes/countries.php';
require_once __DIR__ . '/includes/functions.php'; // sendEmail()
require_once __DIR__ . '/includes/rate_limit.php';

$db = store_db();

// ---------- Small JSON endpoint: which time slots are unavailable for a car on a date ----------
if (isset($_GET['slots'])) {
    header('Content-Type: application/json');
    $carId = (int)($_GET['car'] ?? 0);
    $date  = (string)($_GET['date'] ?? '');
    if ($carId <= 0 || !isset(td_dates()[$date])) {
        echo json_encode(['unavailable' => td_slots()]);
        exit;
    }
    echo json_encode(['unavailable' => td_unavailable_slots($db, $carId, $date)]);
    exit;
}

// ---------- Cars that can be test driven ----------
$cars = $db->query("
    SELECT car_id, brand, model, trim_level, year, price, mileage, `condition`, body_type, transmission, fuel_type
    FROM cars
    WHERE status = 'available' AND approval_status = 'approved'
    ORDER BY brand, model
")->fetchAll(PDO::FETCH_ASSOC);
$carsById = [];
foreach ($cars as $c) $carsById[(int)$c['car_id']] = $c;
$thumbs = store_car_thumbs($db, array_keys($carsById));

$categoryCounts = [];
foreach ($cars as $c) $categoryCounts[$c['body_type']] = ($categoryCounts[$c['body_type']] ?? 0) + 1;

$dates = td_dates();
$slots = td_slots();

// ---------- Prefill ----------
$user = null;
if (store_is_logged_in()) {
    $stmt = $db->prepare("SELECT first_name, last_name, email, phone_number FROM users WHERE user_id = :id");
    $stmt->execute([':id' => (int)$_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$form = [
    'category'      => '',
    'car_id'        => 0,
    'location'      => 'showroom',
    'address'       => '',
    'full_name'     => $user ? trim($user['first_name'] . ' ' . $user['last_name']) : '',
    'email'         => $user['email'] ?? '',
    'phone_country' => 'GH',
    'phone_number'  => '',
    'notes'         => '',
    'drive_date'    => '',
    'drive_time'    => '',
];

// Split a saved "+233..." number back into country + local part
if (!empty($user['phone_number']) && strpos($user['phone_number'], '+') === 0) {
    foreach (PHONE_COUNTRIES as $iso => [$name, $code]) {
        if (strpos($user['phone_number'], '+' . $code) === 0) {
            $form['phone_country'] = $iso;
            $form['phone_number']  = substr($user['phone_number'], strlen($code) + 1);
            break;
        }
    }
} elseif (!empty($user['phone_number'])) {
    $form['phone_number'] = $user['phone_number'];
}

// Coming from a car page: preselect that car
$preCar = (int)($_GET['car'] ?? 0);
if (isset($carsById[$preCar])) {
    $form['car_id']   = $preCar;
    $form['category'] = $carsById[$preCar]['body_type'];
}

// ---------- Submit ----------
$errors = [];
$errorStep = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $k => $v) {
        if (isset($_POST[$k])) $form[$k] = is_string($_POST[$k]) ? trim($_POST[$k]) : $v;
    }
    $form['car_id'] = (int)$form['car_id'];
    if (isset($carsById[$form['car_id']])) $form['category'] = $carsById[$form['car_id']]['body_type'];

    $fail = function (string $msg, int $step) use (&$errors, &$errorStep) {
        $errors[] = $msg;
        if ($errorStep === 0 || $step < $errorStep) $errorStep = $step;
    };

    if (!isset($carsById[$form['car_id']])) $fail('Please choose a car to test drive.', 2);
    if (!isset(TD_LOCATIONS[$form['location']])) $fail('Please choose where you\'d like the test drive.', 3);
    if ($form['location'] === 'home' && mb_strlen($form['address']) < 5) $fail('Please enter the address where we should bring the car.', 3);
    if (mb_strlen($form['full_name']) < 2) $fail('Please enter your full name.', 4);
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) $fail('Please enter a valid email address.', 4);
    [$phone, $phoneError] = phone_international(strtoupper($form['phone_country']), $form['phone_number']);
    if ($phoneError) $fail($phoneError, 4);
    elseif ($phone === '') $fail('Please enter a phone number so we can confirm your booking.', 4);
    if (!isset($dates[$form['drive_date']])) $fail('Please choose a date.', 5);
    if (!in_array($form['drive_time'], $slots, true)) $fail('Please choose a time.', 5);

    // Spam and flood protection: bots fill the hidden field; at most 3 bookings per
    // email and 6 per network (IP) an hour.
    if (empty($errors) && honeypot_tripped()) $fail('Sorry, we could not take that booking. Please try again.', 4);
    if (empty($errors)) {
        $wait = rate_limit_form($db, 'test_drive', $form['email'], 3, 6, 3600);
        if ($wait > 0) $fail('You have made several bookings in a short time. Please try again in ' . ceil($wait / 60) . ' minutes, or contact us.', 4);
    }

    if (empty($errors)) {
        try {
            $db->beginTransaction();
            // Lock the car's bookings for that day so two people can't take the same slot
            $lock = $db->prepare("SELECT booking_id FROM test_drives WHERE car_id = :car AND drive_date = :d FOR UPDATE");
            $lock->execute([':car' => $form['car_id'], ':d' => $form['drive_date']]);

            if (in_array($form['drive_time'], td_unavailable_slots($db, $form['car_id'], $form['drive_date']), true)) {
                $db->rollBack();
                $fail('Sorry, that time was just taken. Please pick another slot.', 5);
            } else {
                $stmt = $db->prepare("
                    INSERT INTO test_drives (car_id, user_id, full_name, email, phone, location, address, drive_date, drive_time, notes)
                    VALUES (:car, :user, :name, :email, :phone, :loc, :addr, :d, :t, :notes)
                ");
                $stmt->execute([
                    ':car'   => $form['car_id'],
                    ':user'  => store_is_logged_in() ? (int)$_SESSION['user_id'] : null,
                    ':name'  => $form['full_name'],
                    ':email' => $form['email'],
                    ':phone' => $phone,
                    ':loc'   => $form['location'],
                    ':addr'  => $form['location'] === 'home' ? $form['address'] : null,
                    ':d'     => $form['drive_date'],
                    ':t'     => $form['drive_time'] . ':00',
                    ':notes' => $form['notes'] !== '' ? $form['notes'] : null,
                ]);
                $bookingId = (int)$db->lastInsertId();
                $db->commit();

                // Confirmation email (the booking is saved even if sending fails)
                $car  = $carsById[$form['car_id']];
                $when = td_when($form['drive_date'], $form['drive_time']);
                $where = $form['location'] === 'home'
                    ? 'We will bring the car to: ' . htmlspecialchars($form['address'])
                    : 'At the ' . htmlspecialchars(STORE_NAME) . ' showroom' . (STORE_ADDRESS !== '' ? ', ' . htmlspecialchars(STORE_ADDRESS) : '');
                $body = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:auto;color:#0f172a">'
                      . '<h2 style="color:#E0101E">Your test drive request is in</h2>'
                      . '<p>Hi ' . htmlspecialchars($form['full_name']) . ',</p>'
                      . '<p>Thanks for booking a test drive with ' . htmlspecialchars(STORE_NAME) . '. Our team will call you shortly to confirm.</p>'
                      . '<table style="width:100%;border-collapse:collapse;background:#f4f5f9;border-radius:8px">'
                      . '<tr><td style="padding:10px;color:#64748b">Reference</td><td style="padding:10px"><b>' . td_ref($bookingId) . '</b></td></tr>'
                      . '<tr><td style="padding:10px;color:#64748b">Car</td><td style="padding:10px"><b>' . htmlspecialchars(store_car_title($car)) . '</b></td></tr>'
                      . '<tr><td style="padding:10px;color:#64748b">When</td><td style="padding:10px"><b>' . htmlspecialchars($when) . '</b></td></tr>'
                      . '<tr><td style="padding:10px;color:#64748b">Where</td><td style="padding:10px">' . $where . '</td></tr>'
                      . '</table><p style="color:#64748b;font-size:13px">Please bring a valid driving licence.</p></div>';
                // Reserved test domains (example.com, .test, .invalid) can never receive mail, so skip them
                $isTestAddress = (bool)preg_match('/@(example\.(com|org|net)|[^@]+\.(test|invalid|example))$/i', $form['email']);
                try {
                    if (!$isTestAddress) @sendEmail($form['email'], 'Test drive booked – ' . td_ref($bookingId), $body);
                } catch (Throwable $e) {
                    // ignore email problems
                }

                $_SESSION['td_last_booking'] = $bookingId;
                header('Location: book-test-drive.php?booked=' . $bookingId);
                exit;
            }
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            $fail('We couldn\'t save your booking. Please try again.', 5);
        }
    }
}

// ---------- Success screen ----------
$booked = null;
if (isset($_GET['booked']) && (int)$_GET['booked'] === (int)($_SESSION['td_last_booking'] ?? 0)) {
    $stmt = $db->prepare("
        SELECT td.*, c.brand, c.model, c.trim_level, c.year
        FROM test_drives td JOIN cars c ON c.car_id = td.car_id
        WHERE td.booking_id = :id
    ");
    $stmt->execute([':id' => (int)$_GET['booked']]);
    $booked = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$steps = ['Choose a category', 'Choose your car', 'Choose location', 'Your details', 'Pick date & time'];
$startStep = $errorStep ?: ($form['car_id'] ? 3 : 1);
$selCountry = isset(PHONE_COUNTRIES[strtoupper($form['phone_country'])]) ? strtoupper($form['phone_country']) : 'GH';

store_header('Book a test drive', 'testdrive');
?>

<div class="td">
    <header class="td-head">
        <h1>Book a test drive</h1>
        <span class="td-line" aria-hidden="true"></span>
        <p>Choose a car, tell us where to meet you, and pick a time that suits you. It's free and takes about a minute.</p>
    </header>

<?php if ($booked): ?>

    <div class="td-body td-done">
        <div class="success-icon"><?php echo store_icon('check', 36); ?></div>
        <h2>Your test drive is booked!</h2>
        <p class="muted">We've sent the details to <strong><?php echo store_e($booked['email']); ?></strong>. Our team will call you on <strong><?php echo store_e($booked['phone']); ?></strong> to confirm.</p>
        <dl class="td-summary">
            <dt>Reference</dt><dd><?php echo td_ref((int)$booked['booking_id']); ?></dd>
            <dt>Car</dt><dd><?php echo store_e(store_car_title($booked)); ?></dd>
            <dt>When</dt><dd><?php echo store_e(td_when($booked['drive_date'], $booked['drive_time'])); ?></dd>
            <dt>Where</dt><dd><?php echo $booked['location'] === 'home' ? store_e($booked['address']) : 'At our showroom' . (STORE_ADDRESS !== '' ? ' · ' . store_e(STORE_ADDRESS) : ''); ?></dd>
        </dl>
        <p class="muted small">Please bring a valid driving licence.</p>
        <div class="td-done-actions">
            <?php if (store_is_logged_in()): ?>
                <a class="btn btn-primary" href="dashboard/test-drives.php">View my test drives</a>
            <?php endif; ?>
            <a class="btn btn-secondary" href="car-details.php?id=<?php echo (int)$booked['car_id']; ?>">Back to the car</a>
            <a class="btn btn-secondary" href="cars.php">Browse more cars</a>
        </div>
    </div>

<?php elseif (empty($cars)): ?>

    <div class="td-body">
        <?php store_empty('car', 'No cars available for test drives right now', "We're restocking. Contact us and we'll let you know when new cars arrive.", 'pages/contact.php', 'Contact us'); ?>
    </div>

<?php else: ?>

    <ol class="td-steps" aria-label="Booking steps">
        <?php foreach ($steps as $i => $label): ?>
            <li data-step-dot="<?php echo $i + 1; ?>">
                <button type="button" class="td-dot" data-goto="<?php echo $i + 1; ?>" aria-label="Step <?php echo $i + 1; ?>: <?php echo store_e($label); ?>">
                    <span class="td-num"><?php echo $i + 1; ?></span>
                    <span class="td-check"><?php echo store_icon('check', 18); ?></span>
                </button>
                <span class="td-label"><?php echo store_e($label); ?></span>
            </li>
        <?php endforeach; ?>
    </ol>

    <form method="post" action="book-test-drive.php" class="td-form" data-td data-start="<?php echo (int)$startStep; ?>" novalidate>
        <?php echo honeypot_field(); ?>
        <div class="td-body">
            <?php if ($errors): ?>
                <div class="alert alert-error"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div>
            <?php endif; ?>

            <!-- 1. Category -->
            <fieldset class="td-step" data-step="1">
                <legend>What type of car would you like to try?</legend>
                <div class="td-cats">
                    <label class="td-cat">
                        <input type="radio" name="category" value="all" <?php echo $form['category'] === '' || $form['category'] === 'all' ? 'checked' : ''; ?>>
                        <span><?php echo store_icon('grid', 22); ?><strong>All cars</strong><small><?php echo count($cars); ?> available</small></span>
                    </label>
                    <?php foreach (STORE_BODY_TYPES as $key => $label): if (empty($categoryCounts[$key])) continue; ?>
                        <label class="td-cat">
                            <input type="radio" name="category" value="<?php echo store_e($key); ?>" <?php echo $form['category'] === $key ? 'checked' : ''; ?>>
                            <span><?php echo store_icon('car', 22); ?><strong><?php echo store_e($label); ?></strong><small><?php echo $categoryCounts[$key]; ?> available</small></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <!-- 2. Car -->
            <fieldset class="td-step" data-step="2">
                <legend>Which car would you like to drive?</legend>
                <div class="td-cars">
                    <?php foreach ($cars as $c): $img = $thumbs[(int)$c['car_id']] ?? null; ?>
                        <label class="td-car" data-body="<?php echo store_e($c['body_type']); ?>">
                            <input type="radio" name="car_id" value="<?php echo (int)$c['car_id']; ?>" required
                                   data-name="<?php echo store_e(store_car_title($c)); ?>"
                                   <?php echo (int)$form['car_id'] === (int)$c['car_id'] ? 'checked' : ''; ?>>
                            <span class="td-car-card">
                                <span class="td-car-img">
                                    <?php if ($img): ?><img src="<?php echo store_e(store_img_src($img)); ?>" alt="" loading="lazy"><?php else: ?><?php echo store_icon('car', 30); ?><?php endif; ?>
                                </span>
                                <span class="td-car-info">
                                    <strong><?php echo store_e(store_car_title($c, false)); ?></strong>
                                    <small><?php echo (int)$c['year']; ?> · <?php echo store_e(store_label($c['transmission'])); ?> · <?php echo store_e(store_label($c['fuel_type'])); ?></small>
                                    <span class="td-car-price"><?php echo store_price($c['price']); ?></span>
                                </span>
                                <span class="td-tick"><?php echo store_icon('check', 16); ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <!-- 3. Location -->
            <fieldset class="td-step" data-step="3">
                <legend>Where would you like the test drive?</legend>
                <div class="td-locs">
                    <label class="td-loc">
                        <input type="radio" name="location" value="showroom" <?php echo $form['location'] !== 'home' ? 'checked' : ''; ?>>
                        <span>
                            <span class="quiz-icon"><?php echo store_icon('store', 22); ?></span>
                            <strong>At our showroom</strong>
                            <small><?php echo STORE_ADDRESS !== '' ? store_e(STORE_ADDRESS) : 'Visit us and try the car on our test route.'; ?></small>
                        </span>
                    </label>
                    <label class="td-loc">
                        <input type="radio" name="location" value="home" <?php echo $form['location'] === 'home' ? 'checked' : ''; ?>>
                        <span>
                            <span class="quiz-icon"><?php echo store_icon('home', 22); ?></span>
                            <strong>At my home or office</strong>
                            <small>We bring the car to you, anywhere in town.</small>
                        </span>
                    </label>
                </div>
                <div class="form-group td-address" data-address>
                    <label for="td-address">Address *</label>
                    <input id="td-address" type="text" name="address" value="<?php echo store_e($form['address']); ?>" placeholder="House number, street, area, city">
                </div>
            </fieldset>

            <!-- 4. Details -->
            <fieldset class="td-step" data-step="4">
                <legend>Your details</legend>
                <div class="form-row">
                    <div class="form-group">
                        <label for="td-name">Full name *</label>
                        <input id="td-name" type="text" name="full_name" value="<?php echo store_e($form['full_name']); ?>" autocomplete="name" required minlength="2">
                    </div>
                    <div class="form-group">
                        <label for="td-email">Email *</label>
                        <input id="td-email" type="email" name="email" value="<?php echo store_e($form['email']); ?>" autocomplete="email" required>
                    </div>
                </div>
                <div class="form-group">
                    <label for="td-phone">Phone number *</label>
                    <div class="phone-row">
                        <div class="country-pick">
                            <span class="country-face" aria-hidden="true">
                                <span data-country-flag><?php echo country_flag($selCountry); ?></span>
                                <span data-country-code>+<?php echo store_e(PHONE_COUNTRIES[$selCountry][1]); ?></span>
                                <?php echo store_icon('chevron', 14); ?>
                            </span>
                            <select name="phone_country" aria-label="Country code" data-country-select>
                                <?php foreach (PHONE_COUNTRIES as $iso => [$name, $code]): ?>
                                    <option value="<?php echo store_e($iso); ?>" data-flag="<?php echo country_flag($iso); ?>" data-code="+<?php echo store_e($code); ?>"<?php echo $iso === $selCountry ? ' selected' : ''; ?>><?php echo country_flag($iso) . ' ' . store_e($name) . ' (+' . store_e($code) . ')'; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <input id="td-phone" type="tel" name="phone_number" value="<?php echo store_e($form['phone_number']); ?>" placeholder="e.g. 24 123 4567" autocomplete="tel-national" inputmode="tel" required minlength="6">
                    </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <label for="td-notes">Anything we should know? (optional)</label>
                    <textarea id="td-notes" name="notes" rows="3" placeholder="e.g. I'd like to compare it with another car, or please call after 5pm"><?php echo store_e($form['notes']); ?></textarea>
                </div>
            </fieldset>

            <!-- 5. Date & time -->
            <fieldset class="td-step" data-step="5">
                <legend>Pick a date and time</legend>
                <div class="label">Date</div>
                <div class="td-dates">
                    <?php foreach ($dates as $value => $d): ?>
                        <label class="td-date">
                            <input type="radio" name="drive_date" value="<?php echo $value; ?>" required <?php echo $form['drive_date'] === $value ? 'checked' : ''; ?>>
                            <span>
                                <small><?php echo $value === td_now()->format('Y-m-d') ? 'Today' : $d->format('D'); ?></small>
                                <strong><?php echo $d->format('j'); ?></strong>
                                <small><?php echo $d->format('M'); ?></small>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="label" style="margin-top:1.25rem;">Time</div>
                <p class="muted small td-time-hint" data-time-hint>Choose a date to see available times.</p>
                <div class="td-times" data-times>
                    <?php foreach ($slots as $s): ?>
                        <label class="td-time">
                            <input type="radio" name="drive_time" value="<?php echo $s; ?>" required <?php echo $form['drive_time'] === $s ? 'checked' : ''; ?>>
                            <span><?php echo date('g:i a', strtotime($s)); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="td-review" data-review>
                    <h3>Your booking</h3>
                    <dl class="td-summary">
                        <dt>Car</dt><dd data-sum="car">—</dd>
                        <dt>Where</dt><dd data-sum="where">—</dd>
                        <dt>When</dt><dd data-sum="when">—</dd>
                        <dt>Contact</dt><dd data-sum="contact">—</dd>
                    </dl>
                </div>
            </fieldset>
        </div>

        <div class="td-foot">
            <button type="button" class="btn btn-secondary" data-td-back><?php echo store_icon('back', 16); ?> Back</button>
            <span class="td-foot-count" data-td-count></span>
            <button type="button" class="btn btn-primary" data-td-next>Next <?php echo store_icon('arrow', 16); ?></button>
            <button type="submit" class="btn btn-primary" data-td-submit><?php echo store_icon('calendar', 16); ?> Confirm booking</button>
        </div>
    </form>

<?php endif; ?>
</div>

<script>
(function () {
    var form = document.querySelector('[data-td]');
    if (!form) return;
    var steps = Array.prototype.slice.call(form.querySelectorAll('.td-step'));
    var dots = Array.prototype.slice.call(document.querySelectorAll('[data-step-dot]'));
    var back = form.querySelector('[data-td-back]');
    var next = form.querySelector('[data-td-next]');
    var submit = form.querySelector('[data-td-submit]');
    var count = form.querySelector('[data-td-count]');
    var current = 1, furthest = 1;
    var slotsUrl = 'book-test-drive.php?slots=1';

    form.classList.add('is-wizard');

    function val(name) { var el = form.querySelector('[name="' + name + '"]:checked'); return el ? el.value : ''; }
    function field(name) { return form.querySelector('[name="' + name + '"]'); }

    // ---- Step 1 → filter cars in step 2 ----
    function filterCars() {
        var cat = val('category') || 'all';
        form.querySelectorAll('.td-car').forEach(function (card) {
            var show = cat === 'all' || card.dataset.body === cat;
            card.hidden = !show;
            if (!show) card.querySelector('input').checked = false;
        });
    }

    // ---- Step 3: address only for home test drives ----
    function toggleAddress() {
        var home = val('location') === 'home';
        form.querySelector('[data-address]').hidden = !home;
        field('address').required = home;
    }

    // ---- Step 5: load free time slots for the chosen car + date ----
    function loadSlots() {
        var car = val('car_id'), date = val('drive_date');
        var hint = form.querySelector('[data-time-hint]');
        var times = form.querySelectorAll('.td-time input');
        var grid = form.querySelector('[data-times]');
        if (!car || !date) {
            grid.hidden = true;
            hint.textContent = 'Choose a date to see available times.';
            hint.hidden = false;
            return;
        }
        hint.textContent = 'Checking available times…';
        hint.hidden = false;
        fetch(slotsUrl + '&car=' + encodeURIComponent(car) + '&date=' + encodeURIComponent(date))
            .then(function (r) { return r.json(); })
            .then(function (data) {
                var taken = data.unavailable || [];
                var free = 0;
                times.forEach(function (t) {
                    t.disabled = taken.indexOf(t.value) !== -1;
                    if (t.disabled && t.checked) t.checked = false;
                    if (!t.disabled) free++;
                });
                hint.textContent = free ? '' : 'No free times on this day. Please pick another date.';
                hint.hidden = !!free;
                grid.hidden = !free;
                update();
            })
            .catch(function () { times.forEach(function (t) { t.disabled = false; }); hint.hidden = true; grid.hidden = false; });
    }

    function summary() {
        var carInput = form.querySelector('[name="car_id"]:checked');
        var loc = val('location');
        var date = form.querySelector('[name="drive_date"]:checked');
        var time = form.querySelector('[name="drive_time"]:checked');
        var set = function (k, v) { form.querySelector('[data-sum="' + k + '"]').textContent = v || '—'; };
        set('car', carInput ? carInput.dataset.name : '');
        set('where', loc === 'home' ? (field('address').value || 'Your address') : 'At our showroom');
        var when = '';
        if (date) {
            var d = new Date(date.value + 'T12:00:00');
            when = d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' });
            if (time) when += ' at ' + time.nextElementSibling.textContent;
        }
        set('when', when);
        var code = form.querySelector('[data-country-code]').textContent;
        set('contact', [field('full_name').value, field('phone_number').value ? code + ' ' + field('phone_number').value : ''].filter(Boolean).join(' · '));
    }

    function stepValid(n) {
        var step = steps[n - 1];
        if (n === 1) return !!val('category');
        if (n === 2) return !!val('car_id');
        if (n === 3) return !!val('location') && (val('location') !== 'home' || field('address').value.trim().length >= 5);
        if (n === 4) {
            return Array.prototype.every.call(step.querySelectorAll('input[required]'), function (i) { return i.checkValidity(); });
        }
        if (n === 5) return !!val('drive_date') && !!val('drive_time');
        return true;
    }

    function update() {
        next.disabled = !stepValid(current);
        submit.disabled = !stepValid(5) || !stepValid(4) || !stepValid(2);
        summary();
    }

    function show(n) {
        current = Math.max(1, Math.min(n, steps.length));
        furthest = Math.max(furthest, current);
        steps.forEach(function (s, i) { s.hidden = i !== current - 1; });
        dots.forEach(function (d, i) {
            d.classList.toggle('is-active', i === current - 1);
            d.classList.toggle('is-done', i < current - 1 || (i < furthest - 1 && stepValid(i + 1)));
            d.querySelector('button').disabled = i + 1 > furthest;
        });
        back.style.visibility = current === 1 ? 'hidden' : 'visible';
        next.hidden = current === steps.length;
        submit.hidden = current !== steps.length;
        count.textContent = 'Step ' + current + ' of ' + steps.length;
        if (current === 5) loadSlots();
        update();
        var top = document.querySelector('.td');
        if (top && top.getBoundingClientRect().top < 0) top.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    form.addEventListener('change', function (e) {
        var name = e.target.name;
        if (name === 'category') { filterCars(); setTimeout(function () { if (current === 1) show(2); }, 250); }
        if (name === 'car_id') { setTimeout(function () { if (current === 2) show(3); }, 250); }
        if (name === 'location') toggleAddress();
        if (name === 'drive_date') loadSlots();
        update();
    });
    form.addEventListener('input', update);
    next.addEventListener('click', function () {
        if (!stepValid(current)) {
            var bad = steps[current - 1].querySelector('input:invalid');
            if (bad) bad.reportValidity();
            return;
        }
        show(current + 1);
    });
    back.addEventListener('click', function () { show(current - 1); });
    dots.forEach(function (d, i) {
        d.querySelector('button').addEventListener('click', function () { if (i + 1 <= furthest) show(i + 1); });
    });

    // Country code picker
    var select = form.querySelector('[data-country-select]');
    if (select) select.addEventListener('change', function () {
        var opt = select.options[select.selectedIndex];
        form.querySelector('[data-country-flag]').textContent = opt.dataset.flag;
        form.querySelector('[data-country-code]').textContent = opt.dataset.code;
        update();
    });

    filterCars();
    // Keep a preselected car visible even if its category filter was applied
    var pre = form.querySelector('[name="car_id"][checked]');
    if (pre) { pre.checked = true; pre.closest('.td-car').hidden = false; }
    toggleAddress();
    var start = parseInt(form.dataset.start, 10) || 1;
    furthest = start;
    show(start);
})();
</script>

<?php store_footer(); ?>
