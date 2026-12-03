<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Modules\Core\Models\AuditEntry;

uses(RefreshDatabase::class);

function backupSandbox(string $mysqldumpBody): array
{
    $dir = sys_get_temp_dir().'/bms-backup-test-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $script = $dir.'/fake-mysqldump';
    file_put_contents($script, "#!/bin/sh\n".$mysqldumpBody);
    chmod($script, 0755);
    config(['bms.backup_mysqldump' => $script, 'bms.backup_dir' => $dir.'/backups']);

    return [$dir, $dir.'/backups'];
}

const OK_DUMP = <<<'SH'
for a in "$@"; do
  case "$a" in --defaults-extra-file=*) f="${a#--defaults-extra-file=}"; echo "$f" > "$(dirname "$0")/defaults-path"; cp "$f" "$(dirname "$0")/defaults-copy";; esac
done
echo "-- args: $*"
echo "CREATE TABLE fake (id int);"
echo "-- Dump completed on 2026-12-03"
SH;

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/bms-backup-test-*') as $d) {
        File::deleteDirectory($d);
    }
});

it('writes a gzip backup holding the dump output, mode 600, in a 700 folder', function () {
    [, $backups] = backupSandbox(OK_DUMP);

    $this->artisan('bms:backup')->assertExitCode(0);

    $files = glob($backups.'/bms-*.sql.gz');
    expect($files)->toHaveCount(1)
        ->and(basename($files[0]))->toMatch('/^bms-\d{8}-\d{6}\.sql\.gz$/')
        ->and(decoct(fileperms($files[0]) & 0777))->toBe('600')
        ->and(decoct(fileperms($backups) & 0777))->toBe('700')
        ->and(glob($backups.'/*.part'))->toBe([]);
    $sql = gzdecode(file_get_contents($files[0]));
    expect($sql)->toContain('CREATE TABLE fake')
        ->toContain('--single-transaction')->toContain('--skip-lock-tables')
        ->toContain('--no-tablespaces')->toContain('--skip-routines')
        ->toContain('--defaults-extra-file=');
});

it('keeps the password out of the arguments and deletes the defaults file', function () {
    [$dir, $backups] = backupSandbox(OK_DUMP);
    config(['database.connections.'.config('database.default').'.password' => 'S3cret pw"x']);

    $this->artisan('bms:backup')->assertExitCode(0);

    $sql = gzdecode(file_get_contents(glob($backups.'/bms-*.sql.gz')[0]));
    expect($sql)->not->toContain('S3cret');
    expect(file_get_contents($dir.'/defaults-copy'))->toContain('[client]')->toContain('S3cret pw\"x');
    expect(file_exists(trim(file_get_contents($dir.'/defaults-path'))))->toBeFalse();
});

it('records a backup audit entry with file name and size', function () {
    backupSandbox(OK_DUMP);

    $this->artisan('bms:backup')->assertExitCode(0);

    $entry = AuditEntry::query()->where('action', 'backup')->firstOrFail();
    expect($entry->module)->toBe('core')->and($entry->summary)->toMatch('/bms-\d{8}-\d{6}\.sql\.gz.*bytes/');
});

it('removes backups older than 30 days only, and only bms-*.sql.gz files', function () {
    [, $backups] = backupSandbox(OK_DUMP);
    mkdir($backups, 0700);
    foreach (['bms-20260101-000000.sql.gz' => 31, 'bms-20260102-000000.sql.gz' => 29, 'notes.txt' => 90] as $name => $days) {
        file_put_contents($backups.'/'.$name, 'x');
        touch($backups.'/'.$name, time() - $days * 86400);
    }

    $this->artisan('bms:backup')->assertExitCode(0);

    expect(file_exists($backups.'/bms-20260101-000000.sql.gz'))->toBeFalse()
        ->and(file_exists($backups.'/bms-20260102-000000.sql.gz'))->toBeTrue()
        ->and(file_exists($backups.'/notes.txt'))->toBeTrue();
});

it('exits 1, records backup_failed and leaves no file when mysqldump fails', function () {
    [$dir, $backups] = backupSandbox("echo 'partial'\necho 'access denied' >&2\nexit 2\n");

    $this->artisan('bms:backup')->expectsOutputToContain('access denied')->assertExitCode(1);

    expect(glob($backups.'/*'))->toBe([]);
    $entry = AuditEntry::query()->where('action', 'backup_failed')->firstOrFail();
    expect($entry->summary)->toContain('access denied');
    expect(AuditEntry::query()->where('action', 'backup')->exists())->toBeFalse();
});

it('fails clearly when the mysqldump program cannot be started', function () {
    backupSandbox(OK_DUMP);
    config(['bms.backup_mysqldump' => '/nonexistent/mysqldump']);

    $this->artisan('bms:backup')->assertExitCode(1);

    expect(AuditEntry::query()->where('action', 'backup_failed')->exists())->toBeTrue();
});

it('is scheduled daily at 03:30', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command, 'bms:backup'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('30 3 * * *');
});

it('treats a dump without the completed line as a failure', function () {
    [, $backups] = backupSandbox("echo 'CREATE TABLE fake (id int);'\n");

    $this->artisan('bms:backup')->assertExitCode(1);

    expect(glob($backups.'/*'))->toBe([]);
    expect(AuditEntry::query()->where('action', 'backup_failed')->firstOrFail()->summary)->toContain('incomplete');
});

it('treats a short write as a failure and leaves no file', function () {
    [, $backups] = backupSandbox(OK_DUMP);
    app()->bind('core.backup.gzwrite', fn () => fn ($gz, $buffer) => 0);

    $this->artisan('bms:backup')->assertExitCode(1);

    expect(glob($backups.'/*'))->toBe([]);
    expect(AuditEntry::query()->where('action', 'backup_failed')->firstOrFail()->summary)->toContain('Short write');
});

it('refuses backup_keep_days below 1 before dumping', function () {
    [$dir, $backups] = backupSandbox(OK_DUMP);
    config(['bms.backup_keep_days' => 0]);

    $this->artisan('bms:backup')->assertExitCode(1);

    expect(file_exists($dir.'/defaults-path'))->toBeFalse()->and(glob($backups.'/*.gz'))->toBe([]);
    expect(AuditEntry::query()->where('action', 'backup_failed')->firstOrFail()->summary)->toContain('backup_keep_days');
});

it('writes a password with hash, semicolon and backslash correctly', function () {
    [$dir] = backupSandbox(OK_DUMP);
    config(['database.connections.'.config('database.default').'.password' => 'a#b;c\\d']);

    $this->artisan('bms:backup')->assertExitCode(0);

    expect(file_get_contents($dir.'/defaults-copy'))->toContain('password="a#b;c\\\\d"');
});

it('removes stale .part files and tightens the folder mode', function () {
    [, $backups] = backupSandbox(OK_DUMP);
    mkdir($backups, 0755);
    file_put_contents($backups.'/bms-old.sql.gz.part', 'x');
    touch($backups.'/bms-old.sql.gz.part', time() - 2 * 86400);

    $this->artisan('bms:backup')->assertExitCode(0);

    clearstatcache();
    expect(file_exists($backups.'/bms-old.sql.gz.part'))->toBeFalse()
        ->and(decoct(fileperms($backups) & 0777))->toBe('700');
});
