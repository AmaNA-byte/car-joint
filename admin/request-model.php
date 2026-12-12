<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Ask the website maker to add a model or version to the catalogue: full specifications,
// photos, colours and the 3D model. The request is saved here and emailed to the maker
// (MAKER_EMAIL in the private .env, or the site's mail address if that isn't set).
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/functions.php'; // sendEmail()

// Coming from "Version not listed?" on a model: prefill its brand and name
$form = ['brand' => '', 'model' => '', 'version' => '', 'year' => (string)date('Y'), 'notes' => ''];
if ($mid = (int)($_GET['model'] ?? 0)) {
    foreach (store_brand_tree() as $b) if (isset($b['models'][$mid])) { $form['brand'] = $b['name']; $form['model'] = $b['models'][$mid]['name']; }
}
$errors = [];
$sent = !empty($_SESSION['catreq_sent']);
unset($_SESSION['catreq_sent']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_added') {
    $db->prepare("UPDATE catalogue_requests SET status = 'added', updated_at = NOW() WHERE request_id = :id")->execute([':id' => (int)($_POST['request_id'] ?? 0)]);
    header('Location: request-model.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send') {
    foreach ($form as $k => $_) $form[$k] = trim((string)($_POST[$k] ?? ''));
    if (mb_strlen($form['brand']) < 2) $errors[] = 'Enter the brand (e.g. Toyota).';
    if (mb_strlen($form['model']) < 1) $errors[] = 'Enter the model (e.g. Corolla Cross).';
    $year = (int)$form['year'];
    if ($form['year'] !== '' && ($year < 1990 || $year > (int)date('Y') + 2)) $errors[] = 'Enter a valid year, or leave it empty.';
    if (mb_strlen($form['notes']) > 2000) $errors[] = 'Keep the notes under 2,000 characters.';

    if (!$errors) {
        $db->prepare("INSERT INTO catalogue_requests (user_id, brand, model, version, year, notes) VALUES (:u, :b, :m, :v, :y, :n)")
           ->execute([':u' => (int)$_SESSION['user_id'], ':b' => mb_substr($form['brand'], 0, 80), ':m' => mb_substr($form['model'], 0, 100),
                      ':v' => mb_substr($form['version'], 0, 150), ':y' => $year ?: null, ':n' => $form['notes'] ?: null]);
        $to = env('MAKER_EMAIL', '') ?: MAIL_USERNAME;
        if ($to) {
            $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            $who = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: 'An admin';
            @sendEmail($to, 'New model request: ' . trim($form['brand'] . ' ' . $form['model'] . ' ' . $form['version']),
                '<p><strong>' . $h($who) . '</strong> (' . $h($_SESSION['email'] ?? '') . ') would like this car added to ' . $h(STORE_NAME) . ':</p>'
                . '<p><strong>' . $h(trim($form['year'] . ' ' . $form['brand'] . ' ' . $form['model'] . ' ' . $form['version'])) . '</strong></p>'
                . ($form['notes'] ? '<p>' . nl2br($h($form['notes'])) . '</p>' : '')
                . '<p>To do: specifications, photos, colours and the 3D model. Then mark it as added in Admin → Add a car → Request a new model.</p>');
        }
        $_SESSION['catreq_sent'] = true;
        header('Location: request-model.php');
        exit;
    }
}

$requests = $db->query("SELECT r.*, u.first_name FROM catalogue_requests r LEFT JOIN users u ON u.user_id = r.user_id ORDER BY r.status = 'added', r.created_at DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);

admin_header('Request a new model', 'add');
?>

<nav class="breadcrumbs"><a href="cars.php">Cars</a><span aria-hidden="true">/</span><a href="add-car.php">Add a car</a><span aria-hidden="true">/</span><span>Request a new model</span></nav>
<h1 class="page-title">Request a new model</h1>
<p class="page-subtitle">Tell us which car you want to sell. The website team adds its full specifications, photos, colours and 3D model, usually within 2 working days. Then you can add it in a few clicks.</p>

<?php if ($sent): ?><div class="alert alert-success"><?php echo store_icon('check', 18); ?> Request sent. We'll let you know when the model is ready to add.</div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

<div class="admin-form">
    <form method="post" class="card">
        <input type="hidden" name="action" value="send">
        <h2>Which car?</h2>
        <div class="addcar-grid">
            <div><label for="rq-brand">Brand *</label><input id="rq-brand" name="brand" maxlength="80" placeholder="e.g. Toyota" value="<?php echo store_e($form['brand']); ?>" required></div>
            <div><label for="rq-model">Model *</label><input id="rq-model" name="model" maxlength="100" placeholder="e.g. Corolla Cross" value="<?php echo store_e($form['model']); ?>" required></div>
        </div>
        <div class="addcar-grid">
            <div><label for="rq-version">Version / trim</label><input id="rq-version" name="version" maxlength="150" placeholder="e.g. 1.8 Hybrid XLE" value="<?php echo store_e($form['version']); ?>"></div>
            <div><label for="rq-year">Model year</label><input id="rq-year" name="year" type="number" min="1990" max="<?php echo date('Y') + 2; ?>" value="<?php echo store_e($form['year']); ?>"></div>
        </div>
        <label for="rq-notes">Anything that helps <small class="muted">(optional)</small></label>
        <textarea id="rq-notes" name="notes" rows="3" maxlength="2000" placeholder="e.g. a link to the brochure, the colours you'll have in stock"><?php echo store_e($form['notes']); ?></textarea>
        <button class="btn btn-primary btn-lg" type="submit" style="margin-top:1rem;"><?php echo store_icon('mail', 18); ?> Send request</button>
    </form>

    <aside>
        <section class="card">
            <h2>What we set up for you</h2>
            <ul class="addcar-list">
                <li><?php echo store_icon('book', 16); ?> Full specifications for every version</li>
                <li><?php echo store_icon('grid', 16); ?> Photos, colours and interior pictures</li>
                <li><?php echo store_icon('car', 16); ?> The 3D model for the virtual showroom</li>
                <li><?php echo store_icon('gauge', 16); ?> Its place in the virtual test drive</li>
            </ul>
        </section>
        <section class="card">
            <h2>Your requests</h2>
            <?php if (!$requests): ?>
                <p class="muted">No requests yet.</p>
            <?php else: foreach ($requests as $r): ?>
                <div class="addcar-req">
                    <div><strong><?php echo store_e(trim(($r['year'] ? $r['year'] . ' ' : '') . $r['brand'] . ' ' . $r['model'] . ' ' . $r['version'])); ?></strong>
                        <small class="muted"><?php echo store_e(date('j M Y', strtotime($r['created_at']))); ?><?php echo $r['first_name'] ? ' · ' . store_e($r['first_name']) : ''; ?></small></div>
                    <?php if ($r['status'] === 'added'): ?>
                        <span class="badge badge-ok">Added</span>
                    <?php else: ?>
                        <form method="post"><input type="hidden" name="action" value="mark_added"><input type="hidden" name="request_id" value="<?php echo (int)$r['request_id']; ?>">
                            <button class="btn btn-secondary btn-sm" type="submit" title="Mark as added once the model is in the catalogue">Waiting · mark added</button></form>
                    <?php endif; ?>
                </div>
            <?php endforeach; endif; ?>
        </section>
    </aside>
</div>

<?php admin_footer(); ?>
