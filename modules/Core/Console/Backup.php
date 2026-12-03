<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Audit\AuditTrail;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;
use Throwable;

class Backup extends Command
{
    protected $signature = 'bms:backup';

    protected $description = 'Save a gzipped dump of the database to storage/backups and remove old backups';

    public function handle(): int
    {
        $dir = (string) config('bms.backup_dir');
        $name = 'bms-'.now()->format('Ymd-His').'.sql.gz';
        $final = $dir.'/'.$name;
        $part = $final.'.part';
        $defaults = null;
        $gz = null;

        try {
            if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new \RuntimeException("Cannot create the backup folder {$dir}");
            }

            $connection = config('database.connections.'.config('database.default'));
            $defaults = $this->writeDefaultsFile($connection);

            $oldMask = umask(0077);
            try {
                $gz = gzopen($part, 'wb9');
            } finally {
                umask($oldMask);
            }
            if ($gz === false) {
                throw new \RuntimeException("Cannot write {$part}");
            }
            chmod($part, 0600);

            $process = new Process([
                (string) config('bms.backup_mysqldump'),
                '--defaults-extra-file='.$defaults,
                '--single-transaction',
                '--skip-lock-tables',
                '--no-tablespaces',
                '--skip-routines',
                (string) $connection['database'],
            ]);
            $process->setTimeout(1800);
            $process->run(function (string $type, string $buffer) use ($gz): void {
                if ($type === Process::OUT) {
                    gzwrite($gz, $buffer);
                }
            });
            gzclose($gz);
            $gz = null;

            if (! $process->isSuccessful()) {
                $error = trim($process->getErrorOutput()) ?: 'mysqldump exited with code '.$process->getExitCode();
                throw new \RuntimeException($error);
            }

            if (! rename($part, $final)) {
                throw new \RuntimeException("Cannot rename {$part}");
            }
        } catch (Throwable $e) {
            if (is_resource($gz)) {
                @gzclose($gz);
            }
            if (is_file($part)) {
                @unlink($part);
            }
            $message = $e instanceof ProcessStartFailedException ? 'Could not start mysqldump: '.$e->getMessage() : $e->getMessage();
            AuditTrail::record('core', 'backup_failed', 'Database backup failed: '.$message);
            $this->error('Backup failed: '.$message);

            return self::FAILURE;
        } finally {
            if ($defaults !== null && is_file($defaults)) {
                @unlink($defaults);
            }
        }

        $size = filesize($final);
        $this->removeOld($dir);
        AuditTrail::record('core', 'backup', "Database backup {$name} written ({$size} bytes)");
        $this->info("Backup written: {$final} ({$size} bytes)");

        return self::SUCCESS;
    }

    /** Write the client credentials to a private temp file so the password never appears in the process list. */
    private function writeDefaultsFile(array $connection): string
    {
        $quote = fn ($v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v).'"';
        $lines = ['[client]', 'user='.$quote($connection['username'] ?? '')];
        $lines[] = 'password='.$quote($connection['password'] ?? '');
        $lines[] = 'host='.$quote($connection['host'] ?? 'localhost');
        if (! empty($connection['port'])) {
            $lines[] = 'port='.$quote($connection['port']);
        }

        $path = tempnam(sys_get_temp_dir(), 'bmsdump');
        if ($path === false) {
            throw new \RuntimeException('Cannot create a temporary credentials file');
        }
        chmod($path, 0600);
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    /** Delete backup copies older than the keep period; only files named bms-*.sql.gz in the backup folder. */
    private function removeOld(string $dir): void
    {
        $limit = time() - (int) config('bms.backup_keep_days') * 86400;
        foreach (glob($dir.'/bms-*.sql.gz') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < $limit) {
                unlink($file);
            }
        }
    }
}
