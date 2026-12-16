<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Security\SecurityConfig;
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
            if (SecurityConfig::int('backup_keep_days') < 1) {
                throw new \RuntimeException('bms.backup_keep_days must be at least 1; backups were not run');
            }
            if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new \RuntimeException("Cannot create the backup folder {$dir}");
            }
            chmod($dir, 0700);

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
            $process->setTimeout((float) SecurityConfig::int('backup_timeout_seconds'));
            // A test can bind 'core.backup.gzwrite' to simulate a full disk.
            $write = app()->bound('core.backup.gzwrite') ? app('core.backup.gzwrite') : 'gzwrite';
            $tail = '';
            $stderr = '';
            $process->run(function (string $type, string $buffer) use ($gz, $write, $process, &$tail, &$stderr): void {
                if ($type === Process::OUT) {
                    $written = $write($gz, $buffer);
                    if ($written === false || $written < strlen($buffer)) {
                        throw new \RuntimeException('Short write to the backup file (disk full?)');
                    }
                    $tail = substr($tail.$buffer, -512);
                }
                if ($type === Process::ERR && strlen($stderr) < 1000) {
                    $stderr .= $buffer;
                }
                $process->clearOutput();
                $process->clearErrorOutput();
            });
            $closed = gzclose($gz);
            $gz = null;
            if (! $closed) {
                throw new \RuntimeException('Could not finish writing the backup file (disk full?)');
            }

            if (! $process->isSuccessful()) {
                throw new \RuntimeException(trim($stderr) ?: 'mysqldump exited with code '.$process->getExitCode());
            }
            if (! str_contains($tail, '-- Dump completed')) {
                throw new \RuntimeException('The dump is incomplete: mysqldump did not print its "Dump completed" line');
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
            AuditTrail::record('core', 'backup_failed', 'Database backup failed: '.mb_substr($message, 0, 1000));
            $this->error('Backup failed: '.$message);

            return self::FAILURE;
        } finally {
            if ($defaults !== null && is_file($defaults)) {
                @unlink($defaults);
            }
        }

        $size = filesize($final);
        AuditTrail::record('core', 'backup', "Database backup {$name} written ({$size} bytes)");
        $this->removeOld($dir, $final);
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

    /** Delete backup copies older than the keep period, and stale .part files older than a day; never the file just written. */
    private function removeOld(string $dir, string $keep): void
    {
        $limit = time() - SecurityConfig::int('backup_keep_days') * 86400;
        foreach (glob($dir.'/bms-*.sql.gz') ?: [] as $file) {
            if ($file !== $keep && is_file($file) && filemtime($file) < $limit) {
                @unlink($file);
            }
        }
        foreach (glob($dir.'/bms-*.part') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - 86400) {
                @unlink($file);
            }
        }
    }
}
