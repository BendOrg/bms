<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Security\SecurityConfig;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;
use Throwable;

class Backup extends Command
{
    protected $signature = 'bms:backup';

    protected $description = 'Save a gzipped dump of the database and a tar of the uploaded files to storage/backups, and remove old backups';

    /*
     * Two kinds of backup (#336). The nightly one is kept for bms.backup_keep_days and is the one the overdue
     * warning counts. A deploy takes its backup after `artisan down`, and scheduled jobs never run in maintenance
     * mode, so a backup taken while the site is down is a pre-deploy one: named bms-predeploy-*, recorded as
     * backup_pre_deploy, and kept by count (bms.backup_keep_pre_deploy), however many deploys a day brings, and
     * never past bms.backup_keep_days either.
     */

    public function handle(): int
    {
        $dir = (string) config('bms.backup_dir');
        $preDeploy = app()->isDownForMaintenance();
        $stamp = ($preDeploy ? 'bms-predeploy-' : 'bms-').now()->format('Ymd-His');
        $name = $stamp.'.sql.gz';
        $final = $dir.'/'.$name;
        $part = $final.'.part';
        $filesName = $stamp.'-files.tar.gz';
        $filesFinal = $dir.'/'.$filesName;
        $filesPart = $filesFinal.'.part';
        $defaults = null;
        $gz = null;

        try {
            if (SecurityConfig::int('backup_keep_days') < 1) {
                throw new BackupFailure('bms.backup_keep_days must be at least 1; backups were not run');
            }
            if (SecurityConfig::int('backup_keep_pre_deploy') < 1) {
                throw new BackupFailure('bms.backup_keep_pre_deploy must be at least 1; backups were not run');
            }
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new BackupFailure('Cannot create the backup folder', $dir);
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
                throw new BackupFailure('Cannot write the backup file', $part);
            }
            chmod($part, 0600);

            // The data of every table except the transient ones, then only the structure of those, so a
            // restored database has every table the app needs and no sessions, cache or reset tokens.
            $database = (string) $connection['database'];
            $transient = array_values((array) config('bms.backup_structure_only_tables'));
            $this->dump($gz, $defaults, array_merge(
                array_map(fn (string $t) => '--ignore-table='.$database.'.'.$t, $transient),
                [$database],
            ));
            if ($transient !== []) {
                $this->dump($gz, $defaults, array_merge(['--no-data', $database], $transient));
            }

            $closed = gzclose($gz);
            $gz = null;
            if (! $closed) {
                throw new BackupFailure('Could not finish writing the backup file (disk full?)');
            }
            if (! rename($part, $final)) {
                throw new BackupFailure('Cannot rename the backup file', $part);
            }

            $filesNote = $this->archiveFiles($filesPart, $filesFinal) ? " and {$filesName} (".filesize($filesFinal).' bytes)' : ' (no uploaded files folder)';
        } catch (Throwable $e) {
            if (is_resource($gz)) {
                @gzclose($gz);
            }
            foreach ([$part, $filesPart] as $leftover) {
                if (is_file($leftover)) {
                    @unlink($leftover);
                }
            }
            // The audit trail is permanent and widely read, so it gets a fixed sentence. The raw error,
            // which can name the database user and host, goes to the log only.
            $summary = $e instanceof BackupFailure ? $e->getMessage() : 'Unexpected error ('.class_basename($e).')';
            $detail = $e instanceof BackupFailure ? $e->detail : $e->getMessage();
            Log::error('Backup failed', ['summary' => $summary, 'detail' => $detail]);
            AuditTrail::record('core', 'backup_failed', 'Backup failed: '.$summary.'. The log has the details.');
            $this->error('Backup failed: '.$summary.($detail !== '' ? ' ('.$detail.')' : ''));

            return self::FAILURE;
        } finally {
            if ($defaults !== null && is_file($defaults)) {
                @unlink($defaults);
            }
        }

        $size = filesize($final);
        if ($preDeploy) {
            AuditTrail::record('core', 'backup_pre_deploy', "Pre-deploy database backup {$name} written ({$size} bytes){$filesNote}");
        } else {
            AuditTrail::record('core', 'backup', "Database backup {$name} written ({$size} bytes){$filesNote}");
        }
        $this->removeOld($dir, [$final, $filesFinal]);
        $this->info("Backup written: {$final} ({$size} bytes){$filesNote}");

        return self::SUCCESS;
    }

    /** Runs mysqldump with the given extra arguments and appends its output to the open gzip file. */
    private function dump($gz, string $defaults, array $arguments): void
    {
        $process = new Process(array_merge([
            (string) config('bms.backup_mysqldump'),
            '--defaults-extra-file='.$defaults,
            '--single-transaction',
            '--skip-lock-tables',
            '--no-tablespaces',
            '--skip-routines',
        ], $arguments));
        $process->setTimeout((float) SecurityConfig::int('backup_timeout_seconds'));
        // A test can bind 'core.backup.gzwrite' to simulate a full disk.
        $write = app()->bound('core.backup.gzwrite') ? app('core.backup.gzwrite') : 'gzwrite';
        $tail = '';
        $stderr = '';
        // Once the callback has thrown, it ignores later output: Symfony's Process keeps the callback and calls it
        // again when it stops, which the destructor does whenever the object is freed, possibly much later.
        $failed = false;
        try {
            $process->run(function (string $type, string $buffer) use ($gz, $write, $process, &$tail, &$stderr, &$failed): void {
                if ($failed) {
                    return;
                }
                if ($type === Process::OUT) {
                    $written = $write($gz, $buffer);
                    if ($written === false || $written < strlen($buffer)) {
                        $failed = true;
                        throw new BackupFailure('Short write to the backup file (disk full?)');
                    }
                    $tail = substr($tail.$buffer, -512);
                }
                if ($type === Process::ERR && strlen($stderr) < 1000) {
                    $stderr .= $buffer;
                }
                $process->clearOutput();
                $process->clearErrorOutput();
            });
        } catch (ProcessStartFailedException $e) {
            throw new BackupFailure('Could not start mysqldump', $e->getMessage());
        } catch (Throwable $e) {
            // Stop mysqldump now, so it neither runs on nor reaches the callback from the destructor later.
            $process->stop(0);
            throw $e;
        }

        if (! $process->isSuccessful()) {
            throw new BackupFailure('mysqldump exited with code '.$process->getExitCode(), trim($stderr));
        }
        if (! str_contains($tail, '-- Dump completed')) {
            throw new BackupFailure('The dump is incomplete: mysqldump did not print its "Dump completed" line', trim($stderr));
        }
    }

    /** Tars the uploaded files next to the dump. False when there is no uploads folder to save. */
    private function archiveFiles(string $part, string $final): bool
    {
        $source = rtrim((string) config('bms.backup_files_dir'), '/');
        if (! is_dir($source)) {
            return false;
        }

        $oldMask = umask(0077);
        try {
            $process = new Process(['tar', '-czf', $part, '-C', dirname($source), basename($source)]);
            $process->setTimeout((float) SecurityConfig::int('backup_timeout_seconds'));
            try {
                $process->run();
            } catch (ProcessStartFailedException $e) {
                throw new BackupFailure('Could not start tar for the uploaded files', $e->getMessage());
            }
        } finally {
            umask($oldMask);
        }
        if (! $process->isSuccessful()) {
            throw new BackupFailure('The archive of the uploaded files failed (tar exited with code '.$process->getExitCode().')', trim(mb_substr($process->getErrorOutput(), 0, 1000)));
        }
        chmod($part, 0600);
        if (! rename($part, $final)) {
            throw new BackupFailure('Cannot rename the archive of the uploaded files', $part);
        }

        return true;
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
            throw new BackupFailure('Cannot create a temporary credentials file');
        }
        chmod($path, 0600);
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    /**
     * Delete every copy older than the keep period (removed people age out of all of them), all but the newest
     * pre-deploy copies, and stale .part files older than a day; never the files just written.
     */
    private function removeOld(string $dir, array $keep): void
    {
        $limit = time() - SecurityConfig::int('backup_keep_days') * 86400;
        foreach (array_merge(glob($dir.'/bms-*.sql.gz') ?: [], glob($dir.'/bms-*-files.tar.gz') ?: []) as $file) {
            if (! in_array($file, $keep, true) && is_file($file) && filemtime($file) < $limit) {
                @unlink($file);
            }
        }

        // Pre-deploy copies are also kept by count. The stamp in the name sorts by time; a dump and its tar share it.
        $stamps = array_map(fn (string $f) => basename($f, '.sql.gz'), glob($dir.'/bms-predeploy-*.sql.gz') ?: []);
        rsort($stamps, SORT_STRING);
        foreach (array_slice($stamps, SecurityConfig::int('backup_keep_pre_deploy')) as $stamp) {
            foreach ([$dir.'/'.$stamp.'.sql.gz', $dir.'/'.$stamp.'-files.tar.gz'] as $file) {
                if (! in_array($file, $keep, true) && is_file($file)) {
                    @unlink($file);
                }
            }
        }
        foreach (glob($dir.'/bms-*.part') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - 86400) {
                @unlink($file);
            }
        }
    }
}
