<?php
// Emergency reset of an admin's two-step login (e.g. the only admin lost their phone).
// Run from a terminal on the server; the tools/ folder is blocked from the web.
//   php tools/reset-admin-2fa.php admin@example.com
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/admin_security.php';

$email = $argv[1] ?? '';
if ($email === '') { fwrite(STDERR, "Usage: php tools/reset-admin-2fa.php admin@example.com\n"); exit(1); }
$db = (new Database())->getConnection();
admin_security_ensure($db);
$stmt = $db->prepare("UPDATE users SET totp_secret = NULL, totp_last_step = NULL WHERE email = :e AND role = 'admin'");
$stmt->execute([':e' => $email]);
if ($stmt->rowCount() === 0) { fwrite(STDERR, "No admin with two-step login found for that email.\n"); exit(1); }
admin_audit($db, 'two-step login reset from the server terminal', ['email' => $email], null, 'server');
echo "Done. They will be asked to set up two-step login again after their password.\n";
