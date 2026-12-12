<?php
require_once __DIR__ . '/../includes/security.php'; // keep first: session, CSRF, headers
require_once 'auth.php'; // admin-only + $db + h()
require_once __DIR__ . '/../includes/admin_layout.php';
// Two-step login for admins: set up an authenticator app, move it to a new phone,
// or reset another admin who lost their phone.

$me = (int)$_SESSION['user_id'];
$hasIt = admin_has_2fa($db, $me);
$errors = [];
$notice = '';
$action = $_POST['action'] ?? '';

if ($action === 'enable' && !$hasIt) {
    $secret = $_SESSION['totp_setup'] ?? '';
    $step = $secret ? totp_match($secret, (string)($_POST['code'] ?? '')) : null;
    if ($step === null) {
        $errors[] = 'That code did not match. Make sure you added the key exactly, then type the newest code.';
    } else {
        $db->prepare("UPDATE users SET totp_secret = :s, totp_last_step = :st WHERE user_id = :id")
           ->execute([':s' => admin_encrypt($secret), ':st' => $step, ':id' => $me]);
        unset($_SESSION['totp_setup']);
        session_regenerate_id(true);
        $_SESSION['2fa_ok'] = true;
        admin_audit($db, 'two-step login turned on');
        $hasIt = true;
        $notice = 'Two-step login is on. From now on you will be asked for a code after your password.';
    }
} elseif ($action === 'new_phone' && $hasIt) {
    if (!admin_verify_code($db, $me, (string)($_POST['code'] ?? ''))) {
        $errors[] = 'Type the current code from your old phone to move two-step login to a new one.';
    } else {
        $db->prepare("UPDATE users SET totp_secret = NULL, totp_last_step = NULL WHERE user_id = :id")->execute([':id' => $me]);
        admin_audit($db, 'two-step login reset to move to a new phone');
        header('Location: two-factor.php');   // auth.php keeps them here until the new phone is set up
        exit;
    }
} elseif ($action === 'reset_other' && $hasIt) {
    $other = (int)($_POST['user_id'] ?? 0);
    if ($other === $me) {
        $errors[] = 'Use "Move to a new phone" for your own account.';
    } elseif (!admin_verify_code($db, $me, (string)($_POST['code'] ?? ''))) {
        $errors[] = 'Type your own current code to confirm the reset.';
    } else {
        $db->prepare("UPDATE users SET totp_secret = NULL, totp_last_step = NULL WHERE user_id = :id AND role = 'admin'")->execute([':id' => $other]);
        admin_audit($db, 'reset another admin\'s two-step login', ['user_id' => $other]);
        $notice = 'Done. They will be asked to set up two-step login again next time they log in.';
    }
}

if (!$hasIt && empty($_SESSION['totp_setup'])) $_SESSION['totp_setup'] = totp_new_secret();
$setupSecret = $_SESSION['totp_setup'] ?? '';

$admins = $db->query("SELECT user_id, first_name, last_name, email, totp_secret IS NOT NULL AS has_2fa FROM users WHERE role = 'admin' ORDER BY first_name")->fetchAll(PDO::FETCH_ASSOC);

admin_header('Two-step login', 'twofactor');
?>
<h1 class="page-title">Two-step login</h1>
<p class="page-subtitle">After your password, you also type a 6-digit code from an app on your phone. A stolen password alone is then not enough to get into the admin panel.</p>

<?php if ($errors): ?><div class="alert alert-error"><?php foreach ($errors as $e) echo store_e($e) . '<br>'; ?></div><?php endif; ?>
<?php if ($notice): ?><div class="alert alert-success"><?php echo store_e($notice); ?></div><?php endif; ?>

<?php if (!$hasIt): ?>
<section class="card" style="max-width:720px;">
    <h2>Set it up (2 minutes)</h2>
    <div class="alert alert-info">Admins must turn this on before using the admin panel.</div>
    <ol class="tf-steps">
        <li>Install an authenticator app on your phone: <strong>Google Authenticator</strong>, <strong>Microsoft Authenticator</strong>, Authy or 1Password.</li>
        <li>In the app choose <strong>Add account → Enter a setup key</strong> and type:
            <div class="tf-key-row">
                <code class="tf-key"><?php echo store_e(trim(chunk_split($setupSecret, 4, ' '))); ?></code>
            </div>
            <small class="muted">Account name: <?php echo store_e($_SESSION['email'] ?? ''); ?> · Type: time-based. On a phone you can instead <a href="<?php echo store_e(totp_uri($setupSecret, $_SESSION['email'] ?? 'admin')); ?>">tap here to add it</a>.</small>
        </li>
        <li>Type the 6-digit code the app shows:</li>
    </ol>
    <form method="post" class="tf-form">
        <input type="hidden" name="action" value="enable">
        <input type="text" name="code" inputmode="numeric" maxlength="7" autocomplete="one-time-code" placeholder="123 456" required aria-label="6-digit code">
        <button class="btn btn-primary" type="submit">Turn on two-step login</button>
    </form>
    <p class="muted small" style="margin-top:1rem;">Keep this key private. Anyone who has it can make codes for your account.</p>
</section>
<?php else: ?>
<section class="card" style="max-width:720px;">
    <h2>Status: <span style="color:var(--ok);">On</span></h2>
    <p class="muted">Got a new phone? Type the current code from your old phone, then set up the new one.</p>
    <form method="post" class="tf-form">
        <input type="hidden" name="action" value="new_phone">
        <input type="text" name="code" inputmode="numeric" maxlength="7" autocomplete="one-time-code" placeholder="Current code" required aria-label="Current code">
        <button class="btn btn-secondary" type="submit">Move to a new phone</button>
    </form>
</section>

<section class="card" style="max-width:720px;">
    <h2>Admins</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Admin</th><th>Two-step login</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($admins as $a): ?>
                <tr>
                    <td><strong><?php echo store_e(trim($a['first_name'] . ' ' . $a['last_name'])); ?></strong><br><small class="muted"><?php echo store_e($a['email']); ?></small></td>
                    <td><?php echo $a['has_2fa'] ? 'On' : '<span class="muted">Not set up yet</span>'; ?></td>
                    <td>
                        <?php if ((int)$a['user_id'] !== $me && $a['has_2fa']): ?>
                            <form method="post" class="tf-form" data-confirm="Reset two-step login for this admin? Only do this if they lost their phone.">
                                <input type="hidden" name="action" value="reset_other">
                                <input type="hidden" name="user_id" value="<?php echo (int)$a['user_id']; ?>">
                                <input type="text" name="code" inputmode="numeric" maxlength="7" placeholder="Your code" required aria-label="Your current code" style="width:7.5rem;">
                                <button class="btn btn-secondary btn-sm" type="submit">Reset (lost phone)</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php admin_footer(); ?>
