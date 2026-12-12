<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Trade-in: customers describe their current car; the team replies with an offer (Admin → Trade-ins).
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/functions.php'; // sendEmail()

$db = store_db();

// The car they'd like to buy (from a listing's "Have a car to trade in?" link)
$car = null;
$carId = (int)($_GET['car'] ?? $_POST['car_id'] ?? 0);
if ($carId) {
    $stmt = $db->prepare("SELECT " . STORE_CAR_COLUMNS . " FROM cars c WHERE c.car_id = :id AND c.approval_status = 'approved'");
    $stmt->execute([':id' => $carId]);
    $car = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

const TI_CONDITIONS = ['excellent' => ['Excellent', 'Like new, no marks'], 'good' => ['Good', 'A few small marks'], 'fair' => ['Fair', 'Visible wear, small repairs needed'], 'poor' => ['Poor', 'Needs work']];
const TI_ACCIDENTS  = ['none' => 'No accidents', 'minor' => 'Minor accident(s), repaired', 'major' => 'Major accident'];

$form = [
    'make' => '', 'model' => '', 'year' => '', 'mileage' => '', 'fuel' => '', 'transmission' => '',
    'car_condition' => 'good', 'accidents' => 'none', 'notes' => '',
    'name' => trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')),
    'email' => $_SESSION['email'] ?? '', 'phone' => '',
];
$errors = [];
$sent = !empty($_SESSION['tradein_sent']);
unset($_SESSION['tradein_sent']);
$thisYear = (int)date('Y');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $k => $v) $form[$k] = trim((string)($_POST[$k] ?? ''));
    if (mb_strlen($form['make']) < 2)  $errors[] = 'Please enter the make (e.g. Toyota).';
    if (mb_strlen($form['model']) < 1) $errors[] = 'Please enter the model (e.g. Corolla).';
    $year = (int)$form['year'];
    if ($year < 1985 || $year > $thisYear + 1) $errors[] = 'Please enter a valid year.';
    $km = (int)preg_replace('/\D/', '', $form['mileage']);
    if ($form['mileage'] === '' || $km > 2000000) $errors[] = 'Please enter the mileage in kilometres.';
    if (!isset(TI_CONDITIONS[$form['car_condition']])) $form['car_condition'] = 'good';
    if (!isset(TI_ACCIDENTS[$form['accidents']])) $form['accidents'] = 'none';
    if (mb_strlen($form['name']) < 2) $errors[] = 'Please enter your name.';
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Please enter a valid email.';
    if (mb_strlen(preg_replace('/\D/', '', $form['phone'])) < 7) $errors[] = 'Please enter a phone number so we can call you about the offer.';
    if (mb_strlen($form['notes']) > 2000) $errors[] = 'Please keep the notes under 2,000 characters.';

    if (!$errors && honeypot_tripped()) $errors[] = 'Sorry, we could not send that. Please try again.';
    if (!$errors) {
        $wait = rate_limit_form($db, 'trade_in', $form['email'], 3, 5, 3600);
        if ($wait > 0) $errors[] = 'You have sent several requests already. Please wait ' . ceil($wait / 60) . ' minutes, or call us.';
    }

    if (!$errors) {
        $db->prepare("INSERT INTO trade_ins (user_id, car_id, name, email, phone, make, model, year, mileage, fuel, transmission, car_condition, accidents, notes, ip)
                      VALUES (:u, :c, :n, :e, :p, :mk, :md, :y, :km, :f, :t, :cond, :acc, :notes, :ip)")
           ->execute([
               ':u' => $_SESSION['user_id'] ?? null, ':c' => $car ? (int)$car['car_id'] : null,
               ':n' => mb_substr($form['name'], 0, 120), ':e' => $form['email'], ':p' => mb_substr($form['phone'], 0, 40),
               ':mk' => mb_substr($form['make'], 0, 60), ':md' => mb_substr($form['model'], 0, 60), ':y' => $year, ':km' => $km,
               ':f' => mb_substr($form['fuel'], 0, 20), ':t' => mb_substr($form['transmission'], 0, 20),
               ':cond' => $form['car_condition'], ':acc' => $form['accidents'], ':notes' => $form['notes'] ?: null, ':ip' => rate_limit_ip(),
           ]);
        $to = env('CONTACT_EMAIL', MAIL_USERNAME);
        if ($to) {
            $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            @sendEmail($to, 'Trade-in request: ' . $year . ' ' . $form['make'] . ' ' . $form['model'],
                '<p><strong>' . $h($form['name']) . '</strong> · ' . $h($form['email']) . ' · ' . $h($form['phone']) . '</p>'
                . '<p>' . $h($year . ' ' . $form['make'] . ' ' . $form['model']) . ', ' . number_format($km) . ' km, ' . $h(TI_CONDITIONS[$form['car_condition']][0]) . ', ' . $h(TI_ACCIDENTS[$form['accidents']]) . '</p>'
                . ($car ? '<p>Wants to buy: ' . $h(store_car_title($car)) . '</p>' : '')
                . ($form['notes'] ? '<p>' . nl2br($h($form['notes'])) . '</p>' : '') . '<p>See Admin → Trade-ins to send an offer.</p>');
        }
        $_SESSION['tradein_sent'] = true;
        header('Location: trade-in.php');
        exit;
    }
}

store_header('Trade in your car', 'tradein');
?>

<section class="tradein-hero">
    <span class="finder-badge"><?php echo store_icon('compare', 16); ?> Trade-in</span>
    <h1>Trade in your car</h1>
    <p>Tell us about the car you have now. We'll send you an offer, usually within one working day, and you can take it off the price of your next car.</p>
    <ol class="tradein-steps">
        <li><span>1</span> Describe your car</li>
        <li><span>2</span> Get our offer</li>
        <li><span>3</span> We inspect it at handover</li>
    </ol>
</section>

<?php if ($sent): ?>
    <div class="card contact-sent" style="max-width:720px;margin:0 auto;" role="status">
        <span class="contact-sent-icon"><?php echo store_icon('check', 26); ?></span>
        <div>
            <h2>Thanks, we've got your car's details</h2>
            <p class="muted">Our team will look at it and send you an offer by email or phone. Keep browsing in the meantime.</p>
            <a class="btn btn-primary" href="cars.php">Browse cars</a>
        </div>
    </div>
<?php else: ?>

<form class="card tradein-form" method="post" action="trade-in.php" novalidate>
    <?php echo honeypot_field(); ?>
    <?php if ($car): ?>
        <input type="hidden" name="car_id" value="<?php echo (int)$car['car_id']; ?>">
        <p class="contact-about"><?php echo store_icon('car', 16); ?> Trading in towards: <a href="car-details.php?id=<?php echo (int)$car['car_id']; ?>"><?php echo store_e(store_car_title($car)); ?></a> · <?php echo store_price($car['price']); ?></p>
    <?php endif; ?>
    <?php if ($errors): ?><div class="alert alert-error" role="alert"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

    <h2>Your car</h2>
    <div class="form-row">
        <div class="form-group"><label for="ti-make">Make *</label><input id="ti-make" name="make" maxlength="60" placeholder="e.g. Toyota" value="<?php echo store_e($form['make']); ?>" required></div>
        <div class="form-group"><label for="ti-model">Model *</label><input id="ti-model" name="model" maxlength="60" placeholder="e.g. Corolla" value="<?php echo store_e($form['model']); ?>" required></div>
    </div>
    <div class="form-row">
        <div class="form-group"><label for="ti-year">Year *</label><input id="ti-year" name="year" type="number" min="1985" max="<?php echo $thisYear + 1; ?>" placeholder="<?php echo $thisYear - 6; ?>" value="<?php echo store_e($form['year']); ?>" required></div>
        <div class="form-group"><label for="ti-km">Mileage (km) *</label><input id="ti-km" name="mileage" inputmode="numeric" placeholder="e.g. 85,000" value="<?php echo store_e($form['mileage']); ?>" required></div>
    </div>
    <div class="form-row">
        <div class="form-group"><label for="ti-fuel">Fuel</label>
            <select id="ti-fuel" name="fuel"><option value="">Choose</option><?php foreach (['petrol' => 'Petrol', 'diesel' => 'Diesel', 'hybrid' => 'Hybrid', 'electric' => 'Electric'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $form['fuel'] === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
        <div class="form-group"><label for="ti-trans">Gearbox</label>
            <select id="ti-trans" name="transmission"><option value="">Choose</option><?php foreach (['automatic' => 'Automatic', 'manual' => 'Manual'] as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $form['transmission'] === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
    </div>

    <label class="form-label-strong">Condition</label>
    <div class="choice-cards choice-cards-4" role="radiogroup" aria-label="Condition">
        <?php foreach (TI_CONDITIONS as $k => [$label, $hint]): ?>
            <label class="choice-card"><input type="radio" name="car_condition" value="<?php echo $k; ?>"<?php echo $form['car_condition'] === $k ? ' checked' : ''; ?>><span><strong><?php echo $label; ?></strong><small><?php echo $hint; ?></small></span></label>
        <?php endforeach; ?>
    </div>
    <div class="form-group" style="margin-top:1rem;"><label for="ti-acc">Accident history</label>
        <select id="ti-acc" name="accidents"><?php foreach (TI_ACCIDENTS as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $form['accidents'] === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
    <div class="form-group"><label for="ti-notes">Anything else? <small class="muted">(optional: service history, number of owners, known faults)</small></label>
        <textarea id="ti-notes" name="notes" rows="3" maxlength="2000"><?php echo store_e($form['notes']); ?></textarea></div>

    <h2 style="margin-top:1.25rem;">Your details</h2>
    <div class="form-row">
        <div class="form-group"><label for="ti-name">Name *</label><input id="ti-name" name="name" maxlength="120" autocomplete="name" value="<?php echo store_e($form['name']); ?>" required></div>
        <div class="form-group"><label for="ti-phone">Phone *</label><input id="ti-phone" name="phone" type="tel" maxlength="40" autocomplete="tel" value="<?php echo store_e($form['phone']); ?>" required></div>
    </div>
    <div class="form-group"><label for="ti-email">Email *</label><input id="ti-email" name="email" type="email" maxlength="255" autocomplete="email" value="<?php echo store_e($form['email']); ?>" required></div>

    <button class="btn btn-primary btn-lg" type="submit">Get my offer <?php echo store_icon('arrow', 18); ?></button>
    <p class="muted small" style="margin:0.75rem 0 0;">Free and no obligation. The final price is confirmed after we inspect the car.</p>
</form>
<?php endif; ?>

<?php store_footer(); ?>
