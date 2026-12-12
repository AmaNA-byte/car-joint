<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// Licensing & registration: customers ask Car Joint to handle the DVLA paperwork for their car.
// Requests land in Admin → Messages (topic "licensing").
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/functions.php'; // sendEmail()

$db = store_db();

const LIC_SERVICES = [
    'register'  => ['Registration & number plates', 'First registration with the DVLA for a new or imported car'],
    'renew'     => ['Licence & roadworthy renewal', 'Yearly roadworthy test and road use licence'],
    'transfer'  => ['Change of ownership', 'Put the car in your name after you buy it'],
    'insurance' => ['Insurance', 'Third-party or comprehensive cover, needed before the car goes on the road'],
];

// The car this is about: one of the customer's own orders, or a car on the site
$about = null;
$orderId = (int)($_GET['order'] ?? $_POST['order_id'] ?? 0);
$carId   = (int)($_GET['car'] ?? $_POST['car_id'] ?? 0);
if ($orderId && !empty($_SESSION['user_id'])) {
    $stmt = $db->prepare("SELECT c.car_id, c.year, c.brand, c.model, c.trim_level FROM orders o
                          JOIN order_items oi ON oi.order_id = o.order_id AND oi.item_type = 'car'
                          JOIN cars c ON c.car_id = oi.item_id
                          WHERE o.order_id = :o AND o.buyer_id = :u LIMIT 1");
    $stmt->execute([':o' => $orderId, ':u' => (int)$_SESSION['user_id']]);
    $about = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$about) $orderId = 0;
} else {
    $orderId = 0;
}
if (!$about && $carId) {
    $stmt = $db->prepare("SELECT car_id, year, brand, model, trim_level FROM cars WHERE car_id = :id AND approval_status = 'approved'");
    $stmt->execute([':id' => $carId]);
    $about = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$form = [
    'services' => ['register' => true],
    'car'   => $about ? store_car_title($about) : '',
    'reg'   => '', 'notes' => '',
    'name'  => trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')),
    'email' => $_SESSION['email'] ?? '', 'phone' => '',
];
if (isset(LIC_SERVICES[$_GET['service'] ?? ''])) $form['services'] = [$_GET['service'] => true];
$errors = [];
$sent = !empty($_SESSION['licensing_sent']);
unset($_SESSION['licensing_sent']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $picked = array_values(array_intersect(array_keys(LIC_SERVICES), (array)($_POST['services'] ?? [])));
    $form['services'] = array_fill_keys($picked, true);
    foreach (['car', 'reg', 'notes', 'name', 'email', 'phone'] as $k) $form[$k] = trim((string)($_POST[$k] ?? ''));

    if (!$picked) $errors[] = 'Choose at least one thing we can help with.';
    if (mb_strlen($form['car']) < 3) $errors[] = 'Tell us which car (e.g. 2021 Toyota Corolla).';
    if (mb_strlen($form['name']) < 2) $errors[] = 'Please enter your name.';
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Please enter a valid email.';
    if (mb_strlen(preg_replace('/\D/', '', $form['phone'])) < 7) $errors[] = 'Please enter a phone number so we can arrange things with you.';
    if (mb_strlen($form['notes']) > 2000) $errors[] = 'Please keep the notes under 2,000 characters.';

    if (!$errors && honeypot_tripped()) $errors[] = 'Sorry, we could not send that. Please try again.';
    if (!$errors) {
        $wait = rate_limit_form($db, 'licensing', $form['email'], 3, 5, 3600);
        if ($wait > 0) $errors[] = 'You have sent several requests already. Please wait ' . ceil($wait / 60) . ' minutes, or call us.';
    }

    if (!$errors) {
        $lines = ['Licensing request' . ($orderId ? ' · order #' . $orderId : ''), ''];
        foreach ($picked as $p) $lines[] = '- ' . LIC_SERVICES[$p][0];
        $lines[] = '';
        $lines[] = 'Car: ' . mb_substr($form['car'], 0, 120);
        if ($form['reg'] !== '') $lines[] = 'Registration number: ' . mb_substr($form['reg'], 0, 20);
        if ($form['notes'] !== '') { $lines[] = ''; $lines[] = $form['notes']; }
        $message = implode("\n", $lines);

        $db->prepare("INSERT INTO contact_messages (user_id, car_id, name, email, phone, topic, message, ip)
                      VALUES (:u, :c, :n, :e, :p, 'licensing', :m, :ip)")
           ->execute([
               ':u' => $_SESSION['user_id'] ?? null, ':c' => $about ? (int)$about['car_id'] : null,
               ':n' => mb_substr($form['name'], 0, 120), ':e' => $form['email'], ':p' => mb_substr($form['phone'], 0, 40),
               ':m' => $message, ':ip' => rate_limit_ip(),
           ]);
        $to = env('CONTACT_EMAIL', MAIL_USERNAME);
        if ($to) {
            $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            @sendEmail($to, 'Licensing request: ' . $form['car'],
                '<p><strong>' . $h($form['name']) . '</strong> · ' . $h($form['email']) . ' · ' . $h($form['phone']) . '</p>'
                . '<p>' . nl2br($h($message)) . '</p><p>See Admin → Messages.</p>');
        }
        $_SESSION['licensing_sent'] = true;
        header('Location: licensing.php');
        exit;
    }
}

store_header('Licensing & registration', 'licensing');
?>

<section class="tradein-hero">
    <span class="finder-badge"><?php echo store_icon('shield', 16); ?> Licensing &amp; registration</span>
    <h1>We'll get your car road-ready</h1>
    <p>Skip the queues. Our team handles the paperwork for registration, licensing, roadworthy and change of ownership, and can arrange your insurance.</p>
    <ol class="tradein-steps">
        <li><span>1</span> Tell us what you need</li>
        <li><span>2</span> We send you a quote</li>
        <li><span>3</span> We handle the visits</li>
    </ol>
</section>

<?php if ($sent): ?>
    <div class="card contact-sent" style="max-width:720px;margin:0 auto;" role="status">
        <span class="contact-sent-icon"><?php echo store_icon('check', 26); ?></span>
        <div>
            <h2>Thanks, we've got your request</h2>
            <p class="muted">Our team will call or email you with a quote and the documents we need, usually within one working day.</p>
            <a class="btn btn-primary" href="cars.php">Browse cars</a>
        </div>
    </div>
<?php else: ?>

<form class="card tradein-form" method="post" action="licensing.php" novalidate>
    <?php echo honeypot_field(); ?>
    <?php if ($orderId): ?><input type="hidden" name="order_id" value="<?php echo $orderId; ?>"><?php endif; ?>
    <?php if ($about): ?><input type="hidden" name="car_id" value="<?php echo (int)$about['car_id']; ?>"><?php endif; ?>
    <?php if ($errors): ?><div class="alert alert-error" role="alert"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

    <h2>What can we help with?</h2>
    <div class="choice-cards choice-cards-2" role="group" aria-label="Services">
        <?php foreach (LIC_SERVICES as $k => [$label, $hint]): ?>
            <label class="choice-card"><input type="checkbox" name="services[]" value="<?php echo $k; ?>"<?php echo !empty($form['services'][$k]) ? ' checked' : ''; ?>><span><strong><?php echo store_e($label); ?></strong><small><?php echo store_e($hint); ?></small></span></label>
        <?php endforeach; ?>
    </div>

    <h2 style="margin-top:1.25rem;">Your car</h2>
    <div class="form-row">
        <div class="form-group"><label for="lc-car">Car *</label><input id="lc-car" name="car" maxlength="120" placeholder="e.g. 2021 Toyota Corolla" value="<?php echo store_e($form['car']); ?>" required></div>
        <div class="form-group"><label for="lc-reg">Registration number <small class="muted">(if it has one)</small></label><input id="lc-reg" name="reg" maxlength="20" placeholder="e.g. GR 1234-24" value="<?php echo store_e($form['reg']); ?>"></div>
    </div>
    <div class="form-group"><label for="lc-notes">Anything else? <small class="muted">(optional: when the licence expires, where the car is)</small></label>
        <textarea id="lc-notes" name="notes" rows="3" maxlength="2000"><?php echo store_e($form['notes']); ?></textarea></div>

    <h2 style="margin-top:1.25rem;">Your details</h2>
    <div class="form-row">
        <div class="form-group"><label for="lc-name">Name *</label><input id="lc-name" name="name" maxlength="120" autocomplete="name" value="<?php echo store_e($form['name']); ?>" required></div>
        <div class="form-group"><label for="lc-phone">Phone *</label><input id="lc-phone" name="phone" type="tel" maxlength="40" autocomplete="tel" value="<?php echo store_e($form['phone']); ?>" required></div>
    </div>
    <div class="form-group"><label for="lc-email">Email *</label><input id="lc-email" name="email" type="email" maxlength="255" autocomplete="email" value="<?php echo store_e($form['email']); ?>" required></div>

    <button class="btn btn-primary btn-lg" type="submit">Request a quote <?php echo store_icon('arrow', 18); ?></button>
    <p class="muted small" style="margin:0.75rem 0 0;">Free to ask, no obligation. Government fees are paid at cost and we tell you our service fee before we start.</p>
</form>
<?php endif; ?>

<?php store_footer(); ?>
