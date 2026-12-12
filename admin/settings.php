<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
// Settings, the simple way: your business details, monthly payments, holds & returns. One Save button.
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';

const SET_TERM_CHOICES   = [12, 24, 36, 48, 60, 72, 84];
const SET_HOLD_CHOICES   = [24 => '1 day', 48 => '2 days', 72 => '3 days'];
const SET_RETURN_CHOICES = [0 => 'No returns', 3 => '3 days', 7 => '7 days', 14 => '14 days'];

$errors = [];
$form = [];
foreach (array_keys(STORE_SETTING_DEFAULTS) as $k) $form[$k] = store_setting($k);

if (($_POST['action'] ?? '') === 'save') {
    $in = fn($k) => trim((string)($_POST[$k] ?? ''));
    $terms = array_values(array_intersect(SET_TERM_CHOICES, array_map('intval', (array)($_POST['terms'] ?? []))));
    sort($terms);
    $form = [
        'company_name'        => mb_substr($in('company_name'), 0, 80),
        'company_tagline'     => mb_substr($in('company_tagline'), 0, 120),
        'company_phone'       => mb_substr($in('company_phone'), 0, 40),
        'company_email'       => mb_substr($in('company_email'), 0, 120),
        'company_address'     => mb_substr($in('company_address'), 0, 250),
        'finance_enabled'     => isset($_POST['finance_enabled']) ? '1' : '0',
        'finance_apr'         => (string)(float)$in('finance_apr'),
        'finance_deposit_pct' => (string)(int)$in('finance_deposit_pct'),
        'finance_terms'       => implode(',', $terms),
        'finance_term_months' => (string)(int)$in('finance_term_months'),
        'reserve_hours'       => (string)(int)$in('reserve_hours'),
        'return_days'         => (string)(int)$in('return_days'),
        'cash_enabled'        => isset($_POST['cash_enabled']) ? '1' : '0',
    ];
    if ($form['company_name'] === '') $errors[] = 'Enter your business name.';
    if ($form['company_email'] !== '' && !filter_var($form['company_email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email, or leave it empty.';
    if ($form['company_phone'] !== '' && strlen(preg_replace('/\D/', '', $form['company_phone'])) < 7) $errors[] = 'Enter a full phone number, or leave it empty.';
    if ((float)$form['finance_apr'] < 0 || (float)$form['finance_apr'] > 100) $errors[] = 'Interest rate must be between 0 and 100%.';
    if ((int)$form['finance_deposit_pct'] < 0 || (int)$form['finance_deposit_pct'] > 90) $errors[] = 'Deposit must be between 0 and 90%.';
    if (!$terms) $errors[] = 'Pick at least one payment length.';
    elseif (!in_array((int)$form['finance_term_months'], $terms, true)) $form['finance_term_months'] = (string)max($terms);   // default follows the chosen lengths
    if ((int)$form['reserve_hours'] < 1 || (int)$form['reserve_hours'] > 168) $errors[] = 'Holds can last 1 to 168 hours.';
    if ((int)$form['return_days'] < 0 || (int)$form['return_days'] > 60) $errors[] = 'Return period must be 0 to 60 days.';

    if (!$errors) {
        $st = $db->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        foreach ($form as $k => $v) $st->execute([':k' => $k, ':v' => $v]);
        header('Location: settings.php?saved=1');
        exit;
    }
}
$saved = isset($_GET['saved']);
$chosenTerms = array_map('intval', array_filter(explode(',', $form['finance_terms'])));
$holdChoices = SET_HOLD_CHOICES + [(int)$form['reserve_hours'] => (int)$form['reserve_hours'] . ' hours'];
ksort($holdChoices);
$returnChoices = SET_RETURN_CHOICES + [(int)$form['return_days'] => (int)$form['return_days'] . ' days'];
ksort($returnChoices);

// Paystack: say which mode the keys are in, never show them
$key = defined('PAYSTACK_SECRET_KEY') ? (string)PAYSTACK_SECRET_KEY : (string)env('PAYSTACK_SECRET_KEY', '');
$payMode = $key === '' ? 'missing' : (strpos($key, 'sk_live_') === 0 ? 'live' : (strpos($key, 'sk_test_') === 0 ? 'test' : 'unknown'));

admin_header('Settings', 'settings');
?>

<h1 class="page-title">Settings</h1>
<p class="page-subtitle">How your shop looks and works for customers. Changes apply straight away.</p>

<?php if ($saved): ?><div class="alert alert-success set-wrap"><?php echo store_icon('check', 18); ?> Settings saved.</div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-error set-wrap"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>

<form method="post" class="set-wrap" data-settings>
    <input type="hidden" name="action" value="save">

    <section class="card set-card">
        <div class="set-head"><span class="set-icon"><?php echo store_icon('store', 20); ?></span><div><h2>Your business</h2><p>Shown in the shop's header, footer, emails and contact page.</p></div></div>
        <div class="addcar-grid">
            <div><label for="s-name">Business name *</label><input id="s-name" name="company_name" maxlength="80" value="<?php echo store_e($form['company_name']); ?>" required></div>
            <div><label for="s-tag">Tagline</label><input id="s-tag" name="company_tagline" maxlength="120" value="<?php echo store_e($form['company_tagline']); ?>" placeholder="e.g. Quality cars, sold direct"></div>
            <div><label for="s-phone">Phone</label><input id="s-phone" name="company_phone" type="tel" maxlength="40" value="<?php echo store_e($form['company_phone']); ?>" placeholder="e.g. +233 20 000 0000"></div>
            <div><label for="s-email">Email</label><input id="s-email" name="company_email" type="email" maxlength="120" value="<?php echo store_e($form['company_email']); ?>" placeholder="e.g. hello@carjoint.com"></div>
        </div>
        <label for="s-addr">Showroom address</label>
        <input id="s-addr" name="company_address" maxlength="250" value="<?php echo store_e($form['company_address']); ?>" placeholder="e.g. 12 Spintex Road, Accra">
        <p class="muted small set-note">Leave phone, email or address empty to hide them from customers.</p>
    </section>

    <section class="card set-card">
        <div class="set-head"><span class="set-icon"><?php echo store_icon('wallet', 20); ?></span><div><h2>Monthly payments</h2><p>The “or ₵X/mo” price on cars and the payment calculator. Shown as an estimate, not an offer.</p></div>
            <label class="switch"><input type="checkbox" name="finance_enabled"<?php echo $form['finance_enabled'] === '1' ? ' checked' : ''; ?> data-fin-toggle><span aria-hidden="true"></span><span class="sr-only">Show monthly prices</span></label></div>
        <div data-fin-body<?php echo $form['finance_enabled'] === '1' ? '' : ' hidden'; ?>>
            <div class="addcar-grid">
                <div><label for="s-apr">Interest rate</label><span class="set-unit"><input id="s-apr" name="finance_apr" type="number" step="0.1" min="0" max="100" value="<?php echo store_e($form['finance_apr']); ?>" data-fin><span>% a year</span></span></div>
                <div><label for="s-dep">Minimum deposit</label><span class="set-unit"><input id="s-dep" name="finance_deposit_pct" type="number" min="0" max="90" value="<?php echo store_e($form['finance_deposit_pct']); ?>" data-fin><span>%</span></span></div>
            </div>
            <label class="addcar-label">Payment lengths customers can choose</label>
            <div class="set-chips">
                <?php foreach (SET_TERM_CHOICES as $t): ?>
                    <label><input type="checkbox" name="terms[]" value="<?php echo $t; ?>"<?php echo in_array($t, $chosenTerms, true) ? ' checked' : ''; ?> data-term><span><?php echo $t; ?> months</span></label>
                <?php endforeach; ?>
            </div>
            <label class="addcar-label" for="s-term">Use this length for the “or ₵X/mo” price</label>
            <select id="s-term" name="finance_term_months" data-fin data-default-term>
                <?php foreach (SET_TERM_CHOICES as $t): ?><option value="<?php echo $t; ?>"<?php echo (int)$form['finance_term_months'] === $t ? ' selected' : ''; ?>><?php echo $t; ?> months</option><?php endforeach; ?>
            </select>
            <p class="set-example" aria-live="polite"><?php echo store_icon('info', 16); ?> <span data-fin-example></span></p>
        </div>
    </section>

    <section class="card set-card">
        <div class="set-head"><span class="set-icon"><?php echo store_icon('lock', 20); ?></span><div><h2>Holds &amp; returns</h2><p>How long customers can reserve a car for free, and your money-back guarantee.</p></div></div>
        <label class="addcar-label">Free hold</label>
        <div class="seg"><?php foreach ($holdChoices as $h => $label): ?><label><input type="radio" name="reserve_hours" value="<?php echo $h; ?>"<?php echo (int)$form['reserve_hours'] === $h ? ' checked' : ''; ?>><span><?php echo store_e($label); ?></span></label><?php endforeach; ?></div>
        <label class="addcar-label">Money-back guarantee</label>
        <div class="seg"><?php foreach ($returnChoices as $d => $label): ?><label><input type="radio" name="return_days" value="<?php echo $d; ?>"<?php echo (int)$form['return_days'] === $d ? ' checked' : ''; ?>><span><?php echo store_e($label); ?></span></label><?php endforeach; ?></div>
        <p class="muted small set-note">The returns page and the badges across the shop update with these.</p>
    </section>

    <section class="card set-card">
        <div class="set-head"><span class="set-icon"><?php echo store_icon('shield', 20); ?></span><div><h2>Payments</h2><p>Online payments (card and mobile money) run on Paystack. The keys are kept in a private file on the server, not here.</p></div>
            <?php if ($payMode === 'live'): ?><span class="badge badge-ok" style="text-transform:none;">Live: taking real payments</span>
            <?php elseif ($payMode === 'test'): ?><span class="badge badge-warn" style="text-transform:none;">Test mode: no real money</span>
            <?php else: ?><span class="badge badge-danger" style="text-transform:none;">Not set up</span><?php endif; ?>
        </div>
        <?php if ($payMode !== 'live'): ?><p class="muted small set-note">Ask the website team to switch to live keys when you're ready to take real payments.</p><?php endif; ?>
        <div class="set-row">
            <div><strong>Accept cash at handover</strong><br><small class="muted">Customers can reserve the car and pay cash at the showroom or to the driver. You mark the order paid when you receive the cash.</small></div>
            <label class="switch"><input type="checkbox" name="cash_enabled"<?php echo $form['cash_enabled'] === '1' ? ' checked' : ''; ?>><span aria-hidden="true"></span><span class="sr-only">Accept cash at handover</span></label>
        </div>
    </section>

    <div class="set-save"><button class="btn btn-primary btn-lg" type="submit"><?php echo store_icon('check', 18); ?> Save settings</button></div>
</form>

<script>
// Live example of the monthly price, same formula as the shop (includes/sales.php)
(function () {
    var f = document.querySelector('[data-settings]');
    if (!f) return;
    var toggle = f.querySelector('[data-fin-toggle]'), body = f.querySelector('[data-fin-body]');
    var sel = f.querySelector('[data-default-term]'), out = f.querySelector('[data-fin-example]');
    function money(n) { return '₵' + Math.round(n).toLocaleString('en-GB'); }
    function update() {
        body.hidden = !toggle.checked;
        var chosen = Array.prototype.filter.call(f.querySelectorAll('[data-term]'), function (c) { return c.checked; }).map(function (c) { return c.value; });
        Array.prototype.forEach.call(sel.options, function (o) { o.disabled = chosen.indexOf(o.value) === -1; });
        if (sel.selectedOptions[0] && sel.selectedOptions[0].disabled && chosen.length) sel.value = chosen[chosen.length - 1];
        var price = 500000, dep = parseFloat(f.finance_deposit_pct.value) || 0, apr = parseFloat(f.finance_apr.value) || 0, n = parseInt(sel.value, 10) || 0;
        var loan = Math.max(0, price * (1 - dep / 100)), r = apr / 100 / 12;
        var m = n <= 0 ? 0 : (r > 0 ? loan * r / (1 - Math.pow(1 + r, -n)) : loan / n);
        out.textContent = chosen.length ? 'Example: a ' + money(price) + ' car shows as “or ' + money(m) + '/mo” (' + dep + '% deposit, ' + n + ' months).' : 'Pick at least one payment length.';
    }
    f.addEventListener('input', update);
    f.addEventListener('change', update);
    update();
})();
</script>

<?php admin_footer(); ?>
