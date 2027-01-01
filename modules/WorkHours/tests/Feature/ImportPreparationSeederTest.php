<?php

use Illuminate\Support\Facades\File;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\WorkHours\Models\WhPeriod;
use Modules\WorkHours\Seeders\ImportPreparationSeeder;

beforeEach(function () {
    // The seeder reads storage/app/private/import: point the storage at a temporary folder.
    $this->ipsStorage = sys_get_temp_dir().'/ips-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->ipsStorage.'/app/private/import', 0700, true);
    $this->originalStorage = app()->storagePath();
    app()->useStoragePath($this->ipsStorage);

    config([
        'bms.import_admin_email' => 'admin@example.test',
        'bms.import_admin_first_name' => 'Made-up',
        'bms.import_admin_last_name' => 'Admin',
        'bms.seed_password' => 'a-made-up-password-1',
    ]);
});

afterEach(function () {
    app()->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->ipsStorage);
});

function ipsWritePeriods(string $csv): void
{
    file_put_contents(app()->storagePath().'/app/private/import/work_periods.csv', $csv);
}

function ipsPeriods(): void
{
    ipsWritePeriods("id,d_start,d_end\n2,2017-01-01,2017-06-30\n1,2016-07-01 00:00:00,2016-12-31\n");
}

test('seeds only the admin, residents and the policies from the earliest period', function () {
    ipsPeriods();

    app(ImportPreparationSeeder::class)->run();

    expect(Contact::query()->count())->toBe(1);
    $admin = Contact::query()->first();
    expect($admin->email)->toBe('admin@example.test')
        ->and($admin->login)->toBe(LoginKind::SystemAdmin)
        ->and($admin->password_set_at)->not->toBeNull()
        ->and($admin->details_confirmed_at)->not->toBeNull();
    expect(AccessGroup::query()->pluck('key')->all())->toBe(['residents']);

    $versions = PolicyVersion::query()->get();
    expect($versions)->not->toBeEmpty()->and($versions->count())->toBe(Policy::query()->count());
    foreach ($versions as $version) {
        expect($version->number)->toBe(1)
            ->and($version->status)->toBe(PolicyVersion::ACCEPTED)
            ->and($version->in_effect_from->toDateString())->toBe('2016-07-01')
            ->and($version->adopted_on->toDateString())->toBe('2016-07-01')
            ->and($version->accepted_on->toDateString())->toBe('2016-07-01');
    }
});

test('makes every starter group on staging, where reviewers are put in them', function () {
    ipsPeriods();
    app()->detectEnvironment(fn () => 'staging');

    app(ImportPreparationSeeder::class)->run();

    expect(AccessGroup::query()->pluck('key')->sort()->values()->all())->toBe(
        ['admin-team', 'auditors', 'bookkeepers', 'convenors', 'finance-team', 'house-sitters', 'residents']
    )->and(Contact::query()->count())->toBe(1);
});

test('sets Bend\'s rules: no carry-over, hours offset within a household, and organisations paying for all hours when nothing is billed', function () {
    ipsPeriods();

    app(ImportPreparationSeeder::class)->run();

    expect(PolicyVersionSetting::query()->where('setting_key', 'wh.carry_over')->value('value'))->toBe('none')
        ->and(PolicyVersionSetting::query()->where('setting_key', 'wh.household_offset')->value('value'))->toBe('yes')
        ->and(PolicyVersionSetting::query()->where('setting_key', 'wh.org_billing')->value('value'))->toBe('all_hours')
        ->and(PolicyVersionSetting::query()->where('setting_key', 'wh.rate_per_hour')->exists())->toBeTrue();
});

test('stops naming IMPORT_ADMIN_EMAIL when it is empty', function () {
    ipsPeriods();
    config(['bms.import_admin_email' => '']);

    expect(fn () => app(ImportPreparationSeeder::class)->run())->toThrow(RuntimeException::class, 'IMPORT_ADMIN_EMAIL');
    expect(Contact::query()->count())->toBe(0);
});

test('stops when work_periods.csv is missing', function () {
    expect(fn () => app(ImportPreparationSeeder::class)->run())->toThrow(RuntimeException::class, 'work_periods');
    expect(Contact::query()->count())->toBe(0);
});

test('refuses production', function () {
    ipsPeriods();
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => app(ImportPreparationSeeder::class)->run())->toThrow(RuntimeException::class, 'production');
    expect(Contact::query()->count())->toBe(0);
});

test('gives the Work Contributions Policy a version for each rate of the old BMS, and one from the oldest open period (#449)', function () {
    ipsWritePeriods("id,d_start,d_end,is_closed,sapphs_per_hour\n1,2016-07-01,2016-12-31,1,20.00\n2,2017-01-01,2017-06-30,1,20.00\n3,2017-07-01,2017-12-31,1,25.50\n4,2018-01-01,2018-06-30,1,25.50\n5,2018-07-01,2018-12-31,0,25.50\n6,2019-01-01,2019-06-30,0,25.50\n");

    app(ImportPreparationSeeder::class)->run();

    $versions = Policy::query()->where('key', 'work-contributions')->sole()->versions()->orderBy('number')->get();
    expect($versions->map(fn (PolicyVersion $v): array => [$v->number, $v->in_effect_from->toDateString(), $v->values()['wh.rate_per_hour'], $v->values()['wh.org_billing'], $v->values()['wh.org_passon'], $v->values()['wh.household_offset']])->all())->toBe([
        [1, '2016-07-01', '20', 'shortfall', 'none', 'yes'],
        [2, '2017-07-01', '25.5', 'shortfall', 'none', 'yes'],
        [3, '2018-07-01', '25.5', 'all_hours', 'worked', 'yes'],
    ])->and(PolicyVersion::query()->count())->toBe(Policy::query()->count() + 2)
        // Nothing may store a period yet: it would keep the version in force then.
        ->and(WhPeriod::query()->count())->toBe(0);
});
