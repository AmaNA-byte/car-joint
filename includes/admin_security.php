<?php
/**
 * Admin protections:
 *   1. Two-step login (TOTP): after the password, admins type the 6-digit code
 *      from an authenticator app (Google Authenticator, Microsoft Authenticator,
 *      Authy, 1Password…). The app's secret is stored encrypted with APP_KEY.
 *   2. Audit log: every change an admin submits is recorded (who, what, when, from where).
 *
 * Lost phone? Run from a terminal (not reachable from the web):
 *   php tools/reset-admin-2fa.php admin@example.com
 */
require_once __DIR__ . '/env.php';

const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const TOTP_ISSUER = 'Car Joint';

function admin_security_ensure(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $cols = $db->query("SHOW COLUMNS FROM users LIKE 'totp_%'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('totp_secret', $cols, true))    $db->exec("ALTER TABLE users ADD COLUMN totp_secret VARCHAR(255) NULL");
    if (!in_array('totp_last_step', $cols, true)) $db->exec("ALTER TABLE users ADD COLUMN totp_last_step BIGINT NULL");
    $db->exec("CREATE TABLE IF NOT EXISTS `admin_audit_log` (
        `log_id`     INT(11) NOT NULL AUTO_INCREMENT,
        `user_id`    INT(11) NULL,
        `user_email` VARCHAR(255) NOT NULL DEFAULT '',
        `action`     VARCHAR(80)  NOT NULL,
        `page`       VARCHAR(120) NOT NULL DEFAULT '',
        `details`    TEXT NULL,
        `ip`         VARCHAR(45)  NOT NULL DEFAULT '',
        `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`log_id`),
        KEY `idx_aal_created` (`created_at`),
        KEY `idx_aal_user` (`user_id`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// ---------- Encryption of the stored secret ----------
function admin_secret_key(): string {
    $k = base64_decode((string)env('APP_KEY', ''), true);
    if ($k === false || strlen($k) < 32) throw new RuntimeException('APP_KEY is missing from the private .env file.');
    return substr($k, 0, 32);
}
function admin_encrypt(string $plain): string {
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', admin_secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}
function admin_decrypt(?string $stored): ?string {
    if (!$stored) return null;
    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) < 29) return null;
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', admin_secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : $plain;
}

// ---------- TOTP (RFC 6238) ----------
function totp_new_secret(): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = '';
    foreach (str_split(random_bytes(32)) as $byte) $s .= $alphabet[ord($byte) & 31];
    return $s;   // 32 base32 characters = 160 bits
}
function totp_base32_decode(string $b32): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32))) as $c) {
        $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}
function totp_code(string $secret, int $step): string {
    $hash = hash_hmac('sha1', pack('J', $step), totp_base32_decode($secret), true);
    $o = ord($hash[19]) & 0x0f;
    $n = ((ord($hash[$o]) & 0x7f) << 24) | (ord($hash[$o + 1]) << 16) | (ord($hash[$o + 2]) << 8) | ord($hash[$o + 3]);
    return str_pad((string)($n % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}
/** Returns the matching time step, or null. Allows 30 s of clock drift either way. */
function totp_match(string $secret, string $code, ?int $lastStep = null): ?int {
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== TOTP_DIGITS) return null;
    $now = intdiv(time(), TOTP_PERIOD);
    foreach ([0, -1, 1] as $d) {
        $step = $now + $d;
        if ($lastStep !== null && $step <= $lastStep) continue;   // a code can only be used once
        if (hash_equals(totp_code($secret, $step), $code)) return $step;
    }
    return null;
}
function totp_uri(string $secret, string $email): string {
    return 'otpauth://totp/' . rawurlencode(TOTP_ISSUER . ':' . $email)
        . '?secret=' . $secret . '&issuer=' . rawurlencode(TOTP_ISSUER) . '&digits=' . TOTP_DIGITS . '&period=' . TOTP_PERIOD;
}

/** Checks a code for a user and remembers the step so it can't be replayed. */
function admin_verify_code(PDO $db, int $userId, string $code): bool {
    admin_security_ensure($db);
    $stmt = $db->prepare("SELECT totp_secret, totp_last_step FROM users WHERE user_id = :id");
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $secret = admin_decrypt($row['totp_secret'] ?? null);
    if (!$secret) return false;
    $step = totp_match($secret, $code, $row['totp_last_step'] !== null ? (int)$row['totp_last_step'] : null);
    if ($step === null) return false;
    $db->prepare("UPDATE users SET totp_last_step = :s WHERE user_id = :id")->execute([':s' => $step, ':id' => $userId]);
    return true;
}

function admin_has_2fa(PDO $db, int $userId): bool {
    admin_security_ensure($db);
    $stmt = $db->prepare("SELECT totp_secret FROM users WHERE user_id = :id");
    $stmt->execute([':id' => $userId]);
    return (bool)$stmt->fetchColumn();
}

// ---------- Audit log ----------
function admin_audit(PDO $db, string $action, array $details = [], ?int $userId = null, ?string $email = null): void {
    try {
        admin_security_ensure($db);
        $db->prepare("INSERT INTO admin_audit_log (user_id, user_email, action, page, details, ip)
                      VALUES (:u, :e, :a, :p, :d, :ip)")
           ->execute([
               ':u'  => $userId ?? ($_SESSION['user_id'] ?? null),
               ':e'  => mb_substr($email ?? ($_SESSION['email'] ?? ''), 0, 255),
               ':a'  => mb_substr($action, 0, 80),
               ':p'  => mb_substr(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) . (($q = $_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $q : ''), 0, 120),
               ':d'  => $details ? mb_substr(json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 4000) : null,
               ':ip' => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45),
           ]);
    } catch (Exception $e) {
        error_log('audit log failed: ' . $e->getMessage());
    }
}

/** What an admin form submitted, minus secrets and with long text shortened. */
function admin_audit_post_details(): array {
    $skip = '/^(csrf_token|website|password|.*pass.*|.*secret.*|.*token.*|code)$/i';
    $d = [];
    foreach ($_POST as $k => $v) {
        if (preg_match($skip, (string)$k)) continue;
        if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
        $v = (string)$v;
        $d[$k] = mb_strlen($v) > 120 ? mb_substr($v, 0, 120) . '…' : $v;
    }
    foreach ($_FILES as $k => $f) {
        $names = array_filter((array)($f['name'] ?? []));
        if ($names) $d['files:' . $k] = implode(', ', array_slice($names, 0, 10));
    }
    return $d;
}

// ---------- Finishing a login ----------
/** Starts the logged-in session (called by login.php, and by login-2fa.php for admins). */
function login_finish_session(array $user, bool $remember, bool $twoFactorPassed = false): void {
    session_regenerate_id(true);   // new session ID so a planted one can't be reused
    unset($_SESSION['pending_2fa']);
    $_SESSION['user_id']    = $user['user_id'];
    $_SESSION['email']      = $user['email'];
    $_SESSION['first_name'] = $user['first_name'];
    $_SESSION['last_name']  = $user['last_name'];
    $_SESSION['role']       = $user['role'];
    $_SESSION['last_activity'] = time();
    if ($twoFactorPassed) $_SESSION['2fa_ok'] = true;
    if ($remember) setcookie('user_email', $user['email'], ['expires' => time() + 86400 * 30, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    else           setcookie('user_email', '', ['expires' => time() - 3600, 'path' => '/']);
}
