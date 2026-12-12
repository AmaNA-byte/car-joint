<?php
/**
 * Brute-force protection for login, forgot-password and resend-verification.
 *
 * Every attempt is logged in `auth_attempts`. Before an action runs, the page
 * calls rate_limit_check(), which returns how many seconds the visitor must
 * still wait (0 = allowed). All time maths is done in MySQL with NOW() so PHP
 * and database timezones can never disagree.
 *
 * Login (failed attempts only, counted over the last 24 hours):
 *   per email:  5 fails -> 1 min lock, 10 -> 5 min, 15+ -> 15 min
 *   per IP:    20 fails -> 1 min lock, 40 -> 5 min, 60+ -> 15 min
 *   Once locked, each further failure locks again, so after the first 5
 *   only one guess is possible per lockout period. A correct password
 *   clears that email's failures.
 *
 * Email-sending pages (every request counts, 15-minute window):
 *   per email: 3 requests, per IP: 10 requests.
 */

const RL_LOGIN_WINDOW_SECONDS = 86400;
const RL_LOGIN_TIERS_EMAIL = [15 => 900, 10 => 300, 5 => 60];   // fails => lock seconds
const RL_LOGIN_TIERS_IP    = [60 => 900, 40 => 300, 20 => 60];

const RL_EMAIL_WINDOW_SECONDS = 900;
const RL_EMAIL_LIMIT_PER_EMAIL = 3;
const RL_EMAIL_LIMIT_PER_IP    = 10;

function rate_limit_ensure_table(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS `auth_attempts` (
        `attempt_id`   INT(11) NOT NULL AUTO_INCREMENT,
        `action`       VARCHAR(30)  NOT NULL,
        `identifier`   VARCHAR(255) NOT NULL,
        `ip`           VARCHAR(45)  NOT NULL,
        `attempted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`attempt_id`),
        KEY `idx_aa_identifier` (`action`, `identifier`, `attempted_at`),
        KEY `idx_aa_ip` (`action`, `ip`, `attempted_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;

    // Occasionally purge old rows so the table stays small (cron also does this).
    if (mt_rand(1, 100) === 1) {
        $db->exec("DELETE FROM auth_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY");
    }
}

function rate_limit_ip(): string {
    // REMOTE_ADDR only: X-Forwarded-For can be faked by the client.
    return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45);
}

function rate_limit_normalize(string $identifier): string {
    return strtolower(trim($identifier));
}

/** Log one attempt (a failed login, or a request on an email page). */
function rate_limit_record(PDO $db, string $action, string $identifier): void {
    rate_limit_ensure_table($db);
    $stmt = $db->prepare("INSERT INTO auth_attempts (action, identifier, ip) VALUES (:a, :i, :ip)");
    $stmt->execute([':a' => $action, ':i' => rate_limit_normalize($identifier), ':ip' => rate_limit_ip()]);
}

/** Forget an email's attempts for an action (after a successful login). */
function rate_limit_clear(PDO $db, string $action, string $identifier): void {
    rate_limit_ensure_table($db);
    $stmt = $db->prepare("DELETE FROM auth_attempts WHERE action = :a AND identifier = :i");
    $stmt->execute([':a' => $action, ':i' => rate_limit_normalize($identifier)]);
}

/**
 * Tiered lock: returns seconds left, based on how many attempts happened in
 * the window and how long ago the latest one was.
 */
function rate_limit_tiered(PDO $db, string $action, string $column, string $value, array $tiers, int $window): int {
    $stmt = $db->prepare("SELECT COUNT(*) AS n, TIMESTAMPDIFF(SECOND, MAX(attempted_at), NOW()) AS since_last
                          FROM auth_attempts
                          WHERE action = :a AND `$column` = :v AND attempted_at > NOW() - INTERVAL :w SECOND");
    $stmt->bindValue(':a', $action);
    $stmt->bindValue(':v', $value);
    $stmt->bindValue(':w', $window, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $n = (int)$row['n'];
    foreach ($tiers as $threshold => $lockSeconds) {   // highest threshold first
        if ($n >= $threshold) {
            return max(0, $lockSeconds - (int)$row['since_last']);
        }
    }
    return 0;
}

/**
 * Fixed window: once $limit requests are in the window, wait until the
 * oldest one in the window falls out of it.
 */
function rate_limit_window(PDO $db, string $action, string $column, string $value, int $limit, int $window): int {
    $stmt = $db->prepare("SELECT attempted_at FROM auth_attempts
                          WHERE action = :a AND `$column` = :v AND attempted_at > NOW() - INTERVAL :w SECOND
                          ORDER BY attempted_at DESC LIMIT 1 OFFSET :off");
    $stmt->bindValue(':a', $action);
    $stmt->bindValue(':v', $value);
    $stmt->bindValue(':w', $window, PDO::PARAM_INT);
    $stmt->bindValue(':off', $limit - 1, PDO::PARAM_INT);
    $stmt->execute();
    $oldest = $stmt->fetchColumn();
    if ($oldest === false) return 0;   // fewer than $limit requests

    $stmt = $db->prepare("SELECT GREATEST(0, :w - TIMESTAMPDIFF(SECOND, :t, NOW()))");
    $stmt->bindValue(':w', $window, PDO::PARAM_INT);
    $stmt->bindValue(':t', $oldest);
    $stmt->execute();
    return (int)$stmt->fetchColumn();
}

/** Seconds the visitor must wait before trying $action again (0 = allowed). */
function rate_limit_check(PDO $db, string $action, string $identifier): int {
    rate_limit_ensure_table($db);
    $identifier = rate_limit_normalize($identifier);
    $ip = rate_limit_ip();

    if ($action === 'login') {
        return max(
            rate_limit_tiered($db, $action, 'identifier', $identifier, RL_LOGIN_TIERS_EMAIL, RL_LOGIN_WINDOW_SECONDS),
            rate_limit_tiered($db, $action, 'ip', $ip, RL_LOGIN_TIERS_IP, RL_LOGIN_WINDOW_SECONDS)
        );
    }

    return max(
        rate_limit_window($db, $action, 'identifier', $identifier, RL_EMAIL_LIMIT_PER_EMAIL, RL_EMAIL_WINDOW_SECONDS),
        rate_limit_window($db, $action, 'ip', $ip, RL_EMAIL_LIMIT_PER_IP, RL_EMAIL_WINDOW_SECONDS)
    );
}

function rate_limit_format(int $seconds): string {
    return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
}

/** HTML for the live countdown shown under a lockout message (see auth.js). */
function rate_limit_countdown_html(int $seconds): string {
    return '<div>Try again in <strong data-countdown="' . $seconds . '">'
        . rate_limit_format($seconds) . '</strong>.</div>';
}

/**
 * Limit for public forms (register, test-drive booking): every submit counts.
 * Returns seconds to wait (0 = allowed) and, when allowed, records this submit.
 */
function rate_limit_form(PDO $db, string $action, string $identifier, int $perIdentifier, int $perIp, int $window): int {
    rate_limit_ensure_table($db);
    $identifier = rate_limit_normalize($identifier);
    $wait = max(
        rate_limit_window($db, $action, 'identifier', $identifier, $perIdentifier, $window),
        rate_limit_window($db, $action, 'ip', rate_limit_ip(), $perIp, $window)
    );
    if ($wait === 0) rate_limit_record($db, $action, $identifier);
    return $wait;
}

/**
 * Spam trap: a field people never see (hidden off-screen) but form-filling
 * bots usually complete. If it has a value, the submit came from a bot.
 */
function honeypot_field(): string {
    return '<div aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;">'
         . '<label>Leave this empty<input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>';
}

function honeypot_tripped(): bool {
    return trim((string)($_POST['website'] ?? '')) !== '';
}
