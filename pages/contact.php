<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Contact form: messages are saved for the team (Admin → Messages) and emailed to the shop inbox.
require_once __DIR__ . '/../includes/store.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../includes/functions.php'; // sendEmail()

$db = store_db();
$db->exec("CREATE TABLE IF NOT EXISTS `contact_messages` (
    `message_id` INT(11) NOT NULL AUTO_INCREMENT,
    `user_id`    INT(11) NULL,
    `car_id`     INT(11) NULL,
    `name`       VARCHAR(120) NOT NULL,
    `email`      VARCHAR(255) NOT NULL,
    `phone`      VARCHAR(40)  NOT NULL DEFAULT '',
    `topic`      VARCHAR(40)  NOT NULL DEFAULT 'general',
    `message`    TEXT NOT NULL,
    `status`     ENUM('new','replied','closed') NOT NULL DEFAULT 'new',
    `ip`         VARCHAR(45) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`message_id`), KEY `idx_cm_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

const CONTACT_TOPICS = [
    'car'       => 'A car I\'m interested in',
    'testdrive' => 'Test drives',
    'finance'   => 'Finance / paying monthly',
    'return'    => 'Returning a car (money-back guarantee)',
    'order'     => 'My order or payment',
    'general'   => 'Something else',
];

// Asking about a specific car (link from a listing): show it and prefill the message
$car = null;
$carId = (int)($_GET['car'] ?? $_POST['car_id'] ?? 0);
if ($carId) {
    $stmt = $db->prepare("SELECT " . STORE_CAR_COLUMNS . " FROM cars c WHERE c.car_id = :id AND c.approval_status = 'approved'");
    $stmt->execute([':id' => $carId]);
    $car = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Return request from "My orders": the order must be this customer's and inside the return window
$returnOrder = null;
$returnOrderId = (int)($_GET['order'] ?? $_POST['order_id'] ?? 0);
if ($returnOrderId && !empty($_SESSION['user_id'])) {
    $stmt = $db->prepare("SELECT order_id, order_status, delivery_date, created_at FROM orders WHERE order_id = :o AND buyer_id = :u");
    $stmt->execute([':o' => $returnOrderId, ':u' => (int)$_SESSION['user_id']]);
    $o = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($o && store_return_window($o)['state'] === 'open') {
        $returnOrder = $o;
        if (!$car) {   // link the message to the car in that order
            $stmt = $db->prepare("SELECT " . STORE_CAR_COLUMNS . " FROM order_items oi JOIN cars c ON c.car_id = oi.item_id WHERE oi.order_id = :o AND oi.item_type = 'car' LIMIT 1");
            $stmt->execute([':o' => $returnOrderId]);
            $car = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }
}

$form = [
    'name'    => trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')),
    'email'   => $_SESSION['email'] ?? '',
    'phone'   => '',
    'topic'   => isset(CONTACT_TOPICS[$_GET['topic'] ?? '']) ? $_GET['topic'] : ($car ? 'car' : 'general'),
    'message' => $returnOrder
        ? 'I would like to return order #' . (int)$returnOrder['order_id'] . ($car ? ' (' . store_car_title($car) . ')' : '') . ' under the money-back guarantee. Reason: '
        : ($car
        ? (($_GET['topic'] ?? '') === 'finance'
            ? 'Hi, I\'d like to pay monthly for the ' . store_car_title($car) . ' (' . strip_tags(store_price($car['price'])) . '). What finance options do you have?'
            : 'Hi, I\'m interested in the ' . store_car_title($car) . ' (' . strip_tags(store_price($car['price'])) . '). ')
        : mb_substr((string)($_GET['about'] ?? ''), 0, 1500)),
];
$errors = [];
$sent = !empty($_SESSION['contact_sent']);
unset($_SESSION['contact_sent']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $k => $v) $form[$k] = trim((string)($_POST[$k] ?? ''));
    if (mb_strlen($form['name']) < 2)                         $errors[] = 'Please enter your name.';
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL))   $errors[] = 'Please enter a valid email so we can reply.';
    if (!isset(CONTACT_TOPICS[$form['topic']]))               $form['topic'] = 'general';
    if ($form['topic'] === 'return' && $returnOrder)          $form['message'] = '[Return request · order #' . (int)$returnOrder['order_id'] . "]\n" . $form['message'];
    if (mb_strlen($form['message']) < 10)                     $errors[] = 'Please write a little more so we can help (at least 10 characters).';
    if (mb_strlen($form['message']) > 3000)                   $errors[] = 'Please keep your message under 3,000 characters.';
    if (mb_strlen($form['phone']) > 40)                       $errors[] = 'That phone number looks too long.';

    if (!$errors && honeypot_tripped()) $errors[] = 'Sorry, your message could not be sent. Please try again.';
    if (!$errors) {
        // At most 3 messages per email and 5 per network (IP) an hour
        $wait = rate_limit_form($db, 'contact', $form['email'], 3, 5, 3600);
        if ($wait > 0) $errors[] = 'You have sent several messages already. Please wait ' . ceil($wait / 60) . ' minutes, or call us.';
    }

    if (!$errors) {
        $db->prepare("INSERT INTO contact_messages (user_id, car_id, name, email, phone, topic, message, ip)
                      VALUES (:u, :c, :n, :e, :p, :t, :m, :ip)")
           ->execute([
               ':u' => $_SESSION['user_id'] ?? null, ':c' => $car ? (int)$car['car_id'] : null,
               ':n' => mb_substr($form['name'], 0, 120), ':e' => $form['email'], ':p' => $form['phone'],
               ':t' => $form['topic'], ':m' => $form['message'], ':ip' => rate_limit_ip(),
           ]);

        // Let the team know (the message is saved even if the email fails)
        $to = env('CONTACT_EMAIL', MAIL_USERNAME);
        if ($to) {
            $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            @sendEmail($to, 'New message: ' . CONTACT_TOPICS[$form['topic']] . ' – ' . $form['name'],
                '<p><strong>From:</strong> ' . $h($form['name']) . ' &lt;' . $h($form['email']) . '&gt;' . ($form['phone'] ? ' · ' . $h($form['phone']) : '') . '</p>'
                . ($car ? '<p><strong>About:</strong> ' . $h(store_car_title($car)) . '</p>' : '')
                . '<p>' . nl2br($h($form['message'])) . '</p><p>Reply to the customer directly, or see all messages in Admin → Messages.</p>');
        }
        $_SESSION['contact_sent'] = true;
        header('Location: contact.php');   // so refreshing the page can't send it twice
        exit;
    }
}

store_header('Contact us', 'contact');
?>

<h1 class="page-title">We'd love to hear from you</h1>
<p class="page-subtitle">Questions about a car, an order, or anything else? Send us a message and we'll get back to you, usually within one working day.</p>

<?php if ($sent): ?>
    <div class="card contact-sent" style="max-width:640px;" role="status">
        <span class="contact-sent-icon"><?php echo store_icon('check', 26); ?></span>
        <div>
            <h2>Message sent, thank you!</h2>
            <p class="muted">We've got it and will reply by email soon. In the meantime you can keep browsing or book a test drive.</p>
            <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
                <a class="btn btn-primary" href="../cars.php">Browse cars</a>
                <a class="btn btn-secondary" href="../book-test-drive.php"><?php echo store_icon('calendar', 16); ?> Book a test drive</a>
            </div>
        </div>
    </div>
<?php else: ?>

<?php if (STORE_PHONE !== '' || STORE_EMAIL !== '' || STORE_ADDRESS !== ''): ?>
    <div class="card" style="max-width:640px;"><?php store_contact_lines(); ?></div>
<?php endif; ?>

<?php if ($errors): ?>
    <div class="alert alert-error" style="max-width:640px;" role="alert"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div>
<?php endif; ?>

<form class="card" method="post" action="contact.php" style="max-width:640px;">
    <?php echo honeypot_field(); ?>
    <?php if ($returnOrder): ?>
        <input type="hidden" name="order_id" value="<?php echo (int)$returnOrder['order_id']; ?>">
        <p class="contact-about"><?php echo store_icon('refresh', 16); ?> Return request for order #<?php echo (int)$returnOrder['order_id']; ?> · eligible until <?php echo store_e(date('j F', strtotime(store_return_window($returnOrder)['until']))); ?></p>
    <?php endif; ?>
    <?php if ($car): ?>
        <input type="hidden" name="car_id" value="<?php echo (int)$car['car_id']; ?>">
        <p class="contact-about"><?php echo store_icon('car', 16); ?> About: <a href="../car-details.php?id=<?php echo (int)$car['car_id']; ?>"><?php echo store_e(store_car_title($car)); ?></a></p>
    <?php endif; ?>
    <div class="form-row">
        <div class="form-group">
            <label for="c-name">Your name</label>
            <input id="c-name" name="name" type="text" maxlength="120" autocomplete="name" required value="<?php echo store_e($form['name']); ?>">
        </div>
        <div class="form-group">
            <label for="c-email">Your email</label>
            <input id="c-email" name="email" type="email" maxlength="255" autocomplete="email" required value="<?php echo store_e($form['email']); ?>">
        </div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label for="c-phone">Phone <small class="muted">(optional, if you'd like a call)</small></label>
            <input id="c-phone" name="phone" type="tel" maxlength="40" autocomplete="tel" value="<?php echo store_e($form['phone']); ?>">
        </div>
        <div class="form-group">
            <label for="c-topic">What is it about?</label>
            <select id="c-topic" name="topic">
                <?php foreach (CONTACT_TOPICS as $k => $label): ?>
                    <option value="<?php echo $k; ?>"<?php echo $form['topic'] === $k ? ' selected' : ''; ?>><?php echo store_e($label); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="form-group">
        <label for="c-msg">Your message</label>
        <textarea id="c-msg" name="message" rows="6" maxlength="3000" required><?php echo store_e($form['message']); ?></textarea>
    </div>
    <button class="btn btn-primary" type="submit"><?php echo store_icon('mail', 16); ?> Send message</button>
</form>
<?php endif; ?>

<?php store_footer(); ?>
