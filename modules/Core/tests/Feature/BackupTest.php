<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\AuditEntry;

function backupSandbox(string $mysqldumpBody): array
{
    $dir = sys_get_temp_dir().'/bms-backup-test-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $script = $dir.'/fake-mysqldump';
    file_put_contents($script, "#!/bin/sh\n".$mysqldumpBody);
    chmod($script, 0755);
    config(['bms.backup_mysqldump' => $script, 'bms.backup_dir' => $dir.'/backups', 'bms.backup_files_dir' => $dir.'/private']);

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
    foreach (['bms-20260101-000000.sql.gz' => 31, 'bms-20260102-000000.sql.gz' => 29, 'bms-20260101-000000-files.tar.gz' => 31, 'bms-20260102-000000-files.tar.gz' => 29, 'notes.txt' => 90] as $name => $days) {
        file_put_contents($backups.'/'.$name, 'x');
        touch($backups.'/'.$name, time() - $days * 86400);
    }

    $this->artisan('bms:backup')->assertExitCode(0);

    expect(file_exists($backups.'/bms-20260101-000000.sql.gz'))->toBeFalse()
        ->and(file_exists($backups.'/bms-20260102-000000.sql.gz'))->toBeTrue()
        ->and(file_exists($backups.'/bms-20260101-000000-files.tar.gz'))->toBeFalse()
        ->and(file_exists($backups.'/bms-20260102-000000-files.tar.gz'))->toBeTrue()
        ->and(file_exists($backups.'/notes.txt'))->toBeTrue();
});

it('exits 1, records backup_failed and leaves no file when mysqldump fails', function () {
    [$dir, $backups] = backupSandbox("echo 'partial'\necho 'access denied for user bms@db.example.test' >&2\nexit 2\n");
    Log::spy();

    $this->artisan('bms:backup')->expectsOutputToContain('access denied')->assertExitCode(1);

    expect(glob($backups.'/*'))->toBe([]);
    $entry = AuditEntry::query()->where('action', 'backup_failed')->firstOrFail();
    expect($entry->summary)->toBe('Backup failed: mysqldump exited with code 2. The log has the details.');
    expect(AuditEntry::query()->where('action', 'backup')->exists())->toBeFalse();
    Log::shouldHaveReceived('error')->with('Backup failed', Mockery::on(
        fn (array $context) => str_contains($context['detail'], 'access denied for user bms@db.example.test'),
    ))->once();
});

it('keeps the path of a missing mysqldump out of the audit trail', function () {
    backupSandbox(OK_DUMP);
    config(['bms.backup_mysqldump' => '/secret/place/mysqldump']);

    $this->artisan('bms:backup')->assertExitCode(1);

    expect(AuditEntry::query()->where('action', 'backup_failed')->firstOrFail()->summary)
        ->toStartWith('Backup failed: ')->not->toContain('/secret/place');
});

it('dumps the rows of every table except the transient ones, whose structure follows', function () {
    [$dir, $backups] = backupSandbox(OK_DUMP);
    $db = config('database.connections.'.config('database.default').'.database');

    $this->artisan('bms:backup')->assertExitCode(0);

    $calls = array_values(array_filter(explode("\n", gzdecode(file_get_contents(glob($backups.'/bms-*.sql.gz')[0]))), fn ($l) => str_starts_with($l, '-- args: ')));
    expect($calls)->toHaveCount(2);
    foreach (['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'] as $table) {
        expect($calls[0])->toContain("--ignore-table={$db}.{$table}")
            ->and($calls[1])->toContain(' '.$table);
    }
    expect($calls[0])->not->toContain('--no-data')->toEndWith(' '.$db)
        ->and($calls[1])->toContain('--no-data '.$db.' ');
});

it('saves the uploaded files as a private tar next to the dump', function () {
    [$dir, $backups] = backupSandbox(OK_DUMP);
    mkdir($dir.'/private/policies', 0755, true);
    file_put_contents($dir.'/private/policies/adopted.pdf', '%PDF made-up');

    $this->artisan('bms:backup')->assertExitCode(0);

    $tars = glob($backups.'/bms-*-files.tar.gz');
    expect($tars)->toHaveCount(1)
        ->and(basename($tars[0]))->toMatch('/^bms-\d{8}-\d{6}-files\.tar\.gz$/')
        ->and(decoct(fileperms($tars[0]) & 0777))->toBe('600');
    $sql = glob($backups.'/bms-*.sql.gz')[0];
    expect(basename($tars[0], '-files.tar.gz'))->toBe(basename($sql, '.sql.gz'));
    exec('tar -tzf '.escapeshellarg($tars[0]), $members);
    expect($members)->toContain('private/policies/adopted.pdf');
    expect(AuditEntry::query()->where('action', 'backup')->firstOrFail()->summary)->toContain(basename($tars[0]));
});

it('says so when there is no uploaded files folder', function () {
    [, $backups] = backupSandbox(OK_DUMP);

    $this->artisan('bms:backup')->assertExitCode(0);

    expect(glob($backups.'/*-files.tar.gz'))->toBe([])
        ->and(AuditEntry::query()->where('action', 'backup')->firstOrFail()->summary)->toContain('no uploaded files folder');
});

it('fails when the files cannot be archived, and leaves no part file', function () {
    [$dir, $backups] = backupSandbox(OK_DUMP);
    mkdir($dir.'/private', 0755);
    file_put_contents($dir.'/private/locked.pdf', 'x');
    chmod($dir.'/private/locked.pdf', 0000);

    $this->artisan('bms:backup')->assertExitCode(1);

    chmod($dir.'/private/locked.pdf', 0600);
    expect(glob($backups.'/*.part'))->toBe([])->and(glob($backups.'/*-files.tar.gz'))->toBe([]);
    expect(AuditEntry::query()->where('action', 'backup_failed')->firstOrFail()->summary)->toContain('uploaded files');
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root reads every file');

it('fails clearly when the mysqldump program cannot be started', function () {
    backupSandbox(OK_DUMP);
    config(['bms.backup_mysqldump' => '/nonexistent/mysqldump']);

    $this->artisan('bms:backup')->assertExitCode(1);

    expect(AuditEntry::query()->where('action', 'backup_failed')->exists())->toBeTrue();
});

it('is scheduled daily at 04:30', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command, 'bms:backup'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('30 4 * * *');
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

/*
 * Pre-deploy backups (#336). A deploy takes its backup after `artisan down`, and nightly jobs never run in
 * maintenance mode, so a backup taken while the site is down is a pre-deploy one. Those are kept by count,
 * apart from the nightly ones, and do not count as the nightly backup.
 */
function backupInMaintenanceMode(): void
{
    app()->instance(MaintenanceMode::class, new class implements MaintenanceMode
    {
        public function activate(array $payload): void {}

        public function deactivate(): void {}

        public function active(): bool
        {
            return true;
        }

        public function data(): array
        {
            return [];
        }
    });
}

it('names a backup taken in maintenance mode as a pre-deploy one, with its own audit action', function () {
    [$dir, $backups] = backupSandbox(OK_DUMP);
    mkdir($dir.'/private', 0755, true);
    file_put_contents($dir.'/private/a.pdf', '%PDF made-up');
    backupInMaintenanceMode();

    $this->artisan('bms:backup')->assertExitCode(0);

    expect(array_map('basename', glob($backups.'/*')))->toHaveCount(2)
        ->and(glob($backups.'/bms-predeploy-*.sql.gz'))->toHaveCount(1)
        ->and(basename(glob($backups.'/bms-predeploy-*.sql.gz')[0]))->toMatch('/^bms-predeploy-\d{8}-\d{6}\.sql\.gz$/')
        ->and(glob($backups.'/bms-predeploy-*-files.tar.gz'))->toHaveCount(1);
    expect(AuditEntry::query()->where('action', 'backup')->exists())->toBeFalse();
    expect(AuditEntry::query()->where('action', 'backup_pre_deploy')->firstOrFail()->summary)
        ->toMatch('/^Pre-deploy database backup bms-predeploy-\d{8}-\d{6}\.sql\.gz written/');
});

it('keeps only the newest backup_keep_pre_deploy pre-deploy backups, whatever their age, and leaves the nightly ones', function () {
    [, $backups] = backupSandbox(OK_DUMP);
    config(['bms.backup_keep_pre_deploy' => 2]);
    mkdir($backups, 0700);
    $old = ['bms-predeploy-20261201-100000', 'bms-predeploy-20261202-100000', 'bms-predeploy-20261203-100000'];
    foreach ($old as $stamp) {
        foreach (['.sql.gz', '-files.tar.gz'] as $suffix) {
            file_put_contents($backups.'/'.$stamp.$suffix, 'x');
            touch($backups.'/'.$stamp.$suffix, time() - 3600);
        }
    }
    foreach (['bms-20261201-043000.sql.gz', 'bms-20261202-043000.sql.gz', 'bms-20261203-043000.sql.gz'] as $nightly) {
        file_put_contents($backups.'/'.$nightly, 'x');
    }
    backupInMaintenanceMode();

    $this->artisan('bms:backup')->assertExitCode(0);

    $left = array_map('basename', glob($backups.'/bms-predeploy-*.sql.gz'));
    expect($left)->toHaveCount(2)
        ->and($left)->toContain('bms-predeploy-20261203-100000.sql.gz')
        ->and(file_exists($backups.'/bms-predeploy-20261202-100000-files.tar.gz'))->toBeFalse()
        ->and(file_exists($backups.'/bms-predeploy-20261203-100000-files.tar.gz'))->toBeTrue()
        ->and(glob($backups.'/bms-2*.sql.gz'))->toHaveCount(3);
});

it('removes pre-deploy backups past backup_keep_days too, so removed people age out of them (#336)', function () {
    [, $backups] = backupSandbox(OK_DUMP);
    config(['bms.backup_keep_pre_deploy' => 5]);
    mkdir($backups, 0700);
    foreach (['bms-predeploy-20260101-000000.sql.gz' => 31, 'bms-predeploy-20260102-000000.sql.gz' => 29] as $name => $days) {
        file_put_contents($backups.'/'.$name, 'x');
        touch($backups.'/'.$name, time() - $days * 86400);
    }

    $this->artisan('bms:backup')->assertExitCode(0);

    expect(file_exists($backups.'/bms-predeploy-20260101-000000.sql.gz'))->toBeFalse()
        ->and(file_exists($backups.'/bms-predeploy-20260102-000000.sql.gz'))->toBeTrue();
});

it('refuses backup_keep_pre_deploy below 1 before dumping', function () {
    [, $backups] = backupSandbox(OK_DUMP);
    config(['bms.backup_keep_pre_deploy' => 0]);

    $this->artisan('bms:backup')->assertExitCode(1);

    expect(glob($backups.'/*') ?: [])->toBe([]);
    expect(AuditEntry::query()->where('action', 'backup_failed')->firstOrFail()->summary)->toContain('backup_keep_pre_deploy');
});
