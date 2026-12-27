<?php

use Modules\Core\Import\ImportReport;
use Modules\Core\Import\ImportRun;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Import\OldBmsImporter;
use Modules\Core\Import\OldBmsImporters;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

class ImportCommandTestImporter implements OldBmsImporter
{
    public static bool $problem = false;

    public static bool $fail = false;

    public static array $written = [];

    public function check(OldBmsData $data, ImportReport $report): void
    {
        Contact::factory()->create(['first_name' => 'Checked', 'email' => 'checked@example.test']);
        $report->warning('A made-up warning.');
        if (self::$problem) {
            $report->problem('A made-up problem.');
        }
    }

    public function write(OldBmsData $data, ImportReport $report, ImportRun $run): void
    {
        if (self::$fail) {
            throw new RuntimeException('Made-up failure.');
        }
        self::$written[] = $run->by->id;
        $report->made('things', 2);
    }
}

beforeEach(function () {
    app()->instance(OldBmsImporters::class, $importers = new OldBmsImporters);
    $importers->add(ImportCommandTestImporter::class);
    ImportCommandTestImporter::$problem = false;
    ImportCommandTestImporter::$fail = false;
    ImportCommandTestImporter::$written = [];
    $this->admin = Contact::factory()->systemAdmin()->create(['email' => 'admin@example.test']);
    $this->group = AccessGroup::factory()->create(['key' => 'import-group']);
    $this->folder = sys_get_temp_dir();
});

function importCommandOptions(array $more = []): array
{
    return ['folder' => sys_get_temp_dir(), '--as' => 'admin@example.test', '--access-group' => 'import-group', ...$more];
}

it('prints problems and warnings on --check and writes nothing', function () {
    ImportCommandTestImporter::$problem = true;
    $contacts = Contact::count();
    $entries = AuditEntry::count();

    $this->artisan('bms:import', importCommandOptions(['--check' => true]))
        ->expectsOutputToContain('A made-up problem.')
        ->expectsOutputToContain('A made-up warning.')
        ->assertFailed();

    expect(Contact::count())->toBe($contacts)->and(AuditEntry::count())->toBe($entries)
        ->and(ImportCommandTestImporter::$written)->toBe([]);
});

it('leaves no trace on a clean --check', function () {
    $contacts = Contact::count();
    $entries = AuditEntry::count();

    $this->artisan('bms:import', importCommandOptions(['--check' => true]))->assertSuccessful();

    expect(Contact::count())->toBe($contacts)->and(AuditEntry::count())->toBe($entries)
        ->and(ImportCommandTestImporter::$written)->toBe([]);
});

it('refuses an --as who is not a system admin', function () {
    Contact::factory()->create(['email' => 'plain@example.test']);

    $this->artisan('bms:import', importCommandOptions(['--as' => 'plain@example.test']))
        ->expectsOutputToContain('not an active system admin')
        ->assertFailed();

    expect(ImportCommandTestImporter::$written)->toBe([]);
});

it('refuses an unknown access group key', function () {
    $this->artisan('bms:import', importCommandOptions(['--access-group' => 'nope']))
        ->expectsOutputToContain("No current access group has the key 'nope'.")
        ->assertFailed();
});

it('refuses a read-only access group, whose members can change nothing', function () {
    $readers = AccessGroup::factory()->create(['key' => 'readers', 'name' => 'Readers']);
    $readers->markReadOnly();

    $this->artisan('bms:import', importCommandOptions(['--access-group' => 'readers', '--check' => true]))
        ->expectsOutputToContain("The access group 'readers' (Readers) only reads")
        ->assertFailed();

    expect(ImportCommandTestImporter::$written)->toBe([]);
});

it('writes nothing when a check finds a problem', function () {
    ImportCommandTestImporter::$problem = true;

    $this->artisan('bms:import', importCommandOptions())->assertFailed();

    expect(ImportCommandTestImporter::$written)->toBe([])
        ->and(AuditEntry::query()->where('action', 'old_bms_import_started')->count())->toBe(0);
});

it('records the start and finish audit entries as the --as admin', function () {
    $this->artisan('bms:import', importCommandOptions())
        ->expectsOutputToContain('things: 2')
        ->assertSuccessful();

    expect(ImportCommandTestImporter::$written)->toBe([$this->admin->id]);
    $started = AuditEntry::query()->where('action', 'old_bms_import_started')->sole();
    $finished = AuditEntry::query()->where('action', 'old_bms_import_finished')->sole();
    expect($started->user_id)->toBe($this->admin->id)
        ->and($finished->user_id)->toBe($this->admin->id)
        ->and($finished->summary)->toContain('things: 2');
    expect(Contact::query()->where('email', 'checked@example.test')->count())->toBe(0);
});

it('says the database holds part of it when an importer fails', function () {
    ImportCommandTestImporter::$fail = true;

    $this->artisan('bms:import', importCommandOptions())
        ->expectsOutputToContain('The import stopped part way. The database now holds part of it: rebuild the database before trying again.')
        ->expectsOutputToContain('Made-up failure.')
        ->assertFailed();
});

/** Staging as it must be before real data goes on it, with the given settings changed. */
function importCommandStaging(array $change = []): void
{
    app()->detectEnvironment(fn () => 'staging');
    config([
        'bms.staging_mail_to' => ['reviewer@example.test'],
        'bms.turnstile_site_key' => '0x4AAAAAAAmadeupsite',
        'bms.turnstile_secret_key' => '0x4AAAAAAAmadeupsecret',
        'bms.import_admin_email' => 'admin@example.test',
        'bms.import_admin_first_name' => 'Made-up',
        'bms.import_admin_last_name' => 'Admin',
        'bms.seed_password' => 'made-up-seed-pass',
        ...$change,
    ]);
}

it('runs on staging once staging is safe for real data', function () {
    importCommandStaging();

    $this->artisan('bms:import', importCommandOptions())->expectsOutputToContain('The import finished.')->assertSuccessful();

    expect(ImportCommandTestImporter::$written)->toBe([$this->admin->id]);
});

it('refuses staging until it is safe for real data, on a check and on --ready too', function (array $change, string $names) {
    importCommandStaging($change);

    foreach ([[], ['--check' => true], ['--ready' => true]] as $more) {
        $this->artisan('bms:import', importCommandOptions($more))->expectsOutputToContain($names)->assertFailed();
    }

    expect(ImportCommandTestImporter::$written)->toBe([]);
})->with([
    'no reviewers listed' => [['bms.staging_mail_to' => []], 'BMS_STAGING_MAIL_TO'],
    'a test site key' => [['bms.turnstile_site_key' => '1x00000000000000000000AA'], 'TURNSTILE_SITE_KEY'],
    'a test secret key' => [['bms.turnstile_secret_key' => '1x0000000000000000000000000000000AA'], 'TURNSTILE_SECRET_KEY'],
    'no secret key' => [['bms.turnstile_secret_key' => null], 'TURNSTILE_SECRET_KEY'],
]);

it('answers --ready before the database is prepared, naming what the preparation will need', function () {
    importCommandStaging();
    $this->artisan('bms:import', ['folder' => sys_get_temp_dir(), '--ready' => true])->expectsOutputToContain('ready')->assertSuccessful();

    config(['bms.import_admin_email' => null, 'bms.seed_password' => 'short']);
    $this->artisan('bms:import', ['folder' => sys_get_temp_dir(), '--ready' => true])
        ->expectsOutputToContain('IMPORT_ADMIN_EMAIL')->expectsOutputToContain('SEED_PASSWORD')->assertFailed();

    expect(ImportCommandTestImporter::$written)->toBe([]);
});
