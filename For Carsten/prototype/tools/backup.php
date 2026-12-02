<?php
// Nightly backup: the whole database (mysqldump, gzipped) plus the meter photos, kept for N days.
// cPanel cron, e.g. every night at 2:17am:   17 2 * * *  php /home/ACCOUNT/bms/tools/backup.php
// Then copy storage/backups/ off the server regularly (a second place, e.g. the treasurer's drive) – a backup on the
// same server doesn't help if the server is lost.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Run from the command line or cron.\n"); }
require __DIR__ . '/../core/db.php';
$c = config();
$dir = __DIR__ . '/../storage/backups';
$keep = (int)($c['backup_keep_days'] ?? 30);
if (!is_dir($dir)) mkdir($dir, 0700, true);
if (!preg_match('/dbname=([^;]+)/', $c['db_dsn'], $m)) exit("No dbname in db_dsn.\n");
$db = $m[1]; $host = preg_match('/host=([^;]+)/', $c['db_dsn'], $h) ? $h[1] : 'localhost';
$stamp = date('Y-m-d_His');

// credentials go in a private temp file, never on the command line (other users could see them in the process list)
$cnf = tempnam(sys_get_temp_dir(), 'bmsbk'); chmod($cnf, 0600);
file_put_contents($cnf, "[client]\nuser=\"{$c['db_user']}\"\npassword=\"" . addcslashes((string)$c['db_pass'], '"\\') . "\"\nhost=\"$host\"\n");
$out = "$dir/bms_db_$stamp.sql.gz";
$cmd = 'mysqldump --defaults-extra-file=' . escapeshellarg($cnf) . ' --single-transaction --routines --no-tablespaces ' . escapeshellarg($db) . ' | gzip -9 > ' . escapeshellarg($out) . '; echo ${PIPESTATUS[0]}';
$status = trim((string)shell_exec('bash -c ' . escapeshellarg($cmd)));
unlink($cnf);
if ($status !== '0' || !is_file($out) || filesize($out) < 100) { @unlink($out); fwrite(STDERR, "Database backup FAILED (mysqldump status $status).\n"); exit(1); }
chmod($out, 0600);

// photos (meter readings) – only if there are any
$photos = __DIR__ . '/../storage/photos';
if (glob("$photos/*")) {
    $tar = "$dir/bms_photos_$stamp.tar.gz";
    shell_exec('tar -czf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg(dirname($photos)) . ' photos');
    if (is_file($tar)) chmod($tar, 0600);
}

// tidy: remove backups older than the keep period
$removed = 0;
foreach (glob("$dir/bms_*") as $f) if (filemtime($f) < time() - 86400 * $keep) { unlink($f); $removed++; }

audit_insert(null, 'core', 'backup', 'backup', null, 'Backup made: ' . basename($out) . ' (' . round(filesize($out) / 1024) . ' KB)' . ($removed ? ", $removed old file(s) removed" : ''), null, null, null);
echo "Backup made: " . basename($out) . ' (' . round(filesize($out) / 1024) . " KB)\n";
