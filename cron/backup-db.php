<?php
// Nightly database backup. Run from a terminal or cron (never from the web; cron/ is blocked):
//   php cron/backup-db.php
// Cron example (2:30 every night):
//   30 2 * * * /Applications/XAMPP/xamppfiles/bin/php "/Applications/XAMPP/xamppfiles/htdocs/car_hub 2/cron/backup-db.php"
//
// Saves a compressed copy to car_hub_private/backups/ (outside the web folder) and keeps the newest 14.
// Copy that folder somewhere else too (another disk or cloud storage): a backup on the same
// machine is lost along with the machine.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/env.php';

const BACKUP_KEEP = 14;
$dir = getenv('CARJOINT_BACKUP_DIR') ?: dirname(__DIR__, 3) . '/car_hub_private/backups';
if (!is_dir($dir) && !mkdir($dir, 0700, true)) { fwrite(STDERR, "Cannot create $dir\n"); exit(1); }

$mysqldump = is_executable('/Applications/XAMPP/xamppfiles/bin/mysqldump') ? '/Applications/XAMPP/xamppfiles/bin/mysqldump' : 'mysqldump';

// Password goes in a private temp file, not on the command line (where other users could see it)
$cnf = tempnam(sys_get_temp_dir(), 'cjdb');
chmod($cnf, 0600);
file_put_contents($cnf, "[client]\nuser=\"" . env('BACKUP_DB_USER', env('DB_USER')) . "\"\npassword=\"" . env('BACKUP_DB_PASS', env('DB_PASS')) . "\"\nhost=\"" . env('DB_HOST', 'localhost') . "\"\n");

$file = $dir . '/car_hub_' . date('Y-m-d_His') . '.sql.gz';
$cmd = escapeshellarg($mysqldump) . ' --defaults-extra-file=' . escapeshellarg($cnf)
     . ' --single-transaction --no-tablespaces --default-character-set=utf8mb4 '
     . escapeshellarg(env('DB_NAME', 'car_hub')) . ' | gzip > ' . escapeshellarg($file);
exec('set -o pipefail; ' . $cmd . ' 2>&1', $out, $rc);
if ($rc !== 0) exec('bash -c ' . escapeshellarg('set -o pipefail; ' . $cmd) . ' 2>&1', $out, $rc);
unlink($cnf);

if ($rc !== 0 || !is_file($file) || filesize($file) < 1000) {
    @unlink($file);
    fwrite(STDERR, "Backup FAILED: " . implode("\n", $out) . "\n");
    exit(1);
}
chmod($file, 0600);

// Keep only the newest BACKUP_KEEP files
$all = glob($dir . '/car_hub_*.sql.gz');
rsort($all);
foreach (array_slice($all, BACKUP_KEEP) as $old) unlink($old);

echo 'Backup saved: ' . $file . ' (' . round(filesize($file) / 1024) . " KB)\n";
