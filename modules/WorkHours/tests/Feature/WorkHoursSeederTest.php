<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Core\Settings\PolicySettings;
use Modules\Groups\Models\Group;
use Modules\Groups\Seeders\GroupsSeeder;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Seeders\RegisterSeeder;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\NoteKind;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\UnapprovedTasks;
use Modules\WorkHours\Seeders\WorkHoursSeeder;

beforeEach(function () {
    config(['bms.seed_password' => 'made-up-seed-pass']);
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
    $this->seed(CoreSeeder::class);
    $this->seed(GroupsSeeder::class);
    $this->seed(RegisterSeeder::class);
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new WorkHoursSeeder)->run())->toThrow(RuntimeException::class, 'production');
    expect(Project::count())->toBe(0);
});

it('adds every work-hours setting from the design table, with the cut-off empty', function () {
    $this->seed(WorkHoursSeeder::class);

    $settings = app(PolicySettings::class);
    expect($settings->get('wh.hours_per_period', '2026-12-05'))->toBe('24')
        ->and($settings->get('wh.org_passon_to', '2026-12-05'))->toBe('BENCH')
        ->and(trim($settings->get('wh.cutoff_days', '2026-12-05')))->toBe('')
        ->and(PolicyVersionSetting::where('setting_key', 'like', 'wh.%')->distinct()->count('setting_key'))->toBe(20)
        ->and(PolicyVersion::query()->where('adopted_by', 'Made-up seed data')->firstOrFail()->in_effect_from->toDateString())->toBe('2016-07-01');
});

it('seeds tasks, entries, an exemption, a paper sheet and two board jobs', function () {
    $this->seed(WorkHoursSeeder::class);

    expect(Task::where('name', 'Bend meetings')->whereNotNull('approved_at')->count())->toBe(1)
        ->and(Project::count())->toBeGreaterThanOrEqual(3)
        ->and(Task::whereNull('approved_at')->where('is_board', false)->count())->toBeGreaterThanOrEqual(1)
        ->and(Entry::count())->toBeGreaterThan(10)
        ->and(Entry::whereColumn('worker_contact_id', '!=', 'credit_contact_id')->count())->toBeGreaterThanOrEqual(1)
        ->and(Exemption::where('decision_ref', 'CC 3 Mar 2026')->count())->toBe(1)
        ->and(PaperSheet::where('ref', 'P-2026-001')->whereNull('scan_path')->count())->toBe(1)
        ->and(Entry::whereNotNull('paper_sheet_id')->count())->toBeGreaterThanOrEqual(2)
        ->and(BoardJob::where('state', 'open')->count())->toBe(1);

    $claimed = BoardJob::where('state', 'claimed')->firstOrFail();
    $entry = Entry::findOrFail($claimed->claim_entry_id);
    expect($entry->task_id)->toBe($claimed->task_id)->and($entry->withdrawn_at)->toBeNull();
});

it('puts no project on the committee and gives Energy Resilience one', function () {
    $this->seed(WorkHoursSeeder::class);

    $committee = Group::query()->where('kind', 'committee')->sole();
    $energy = Group::query()->where('name', 'Energy Resilience')->sole();

    expect(Project::where('group_id', $committee->id)->exists())->toBeFalse()
        ->and(Project::where('group_id', $energy->id)->exists())->toBeTrue()
        ->and(BoardJob::query()->join('wh_tasks', 'wh_tasks.id', '=', 'wh_board_jobs.task_id')->join('wh_projects', 'wh_projects.id', '=', 'wh_tasks.project_id')->where('wh_projects.group_id', $committee->id)->exists())->toBeFalse();
});

it('keeps every entry within the day maximum and the current and previous periods', function () {
    $this->seed(WorkHoursSeeder::class);

    $calendar = app(PeriodCalendar::class);
    $current = $calendar->containing('2026-12-05');
    $previous = $calendar->previous($current);

    foreach (Entry::all() as $entry) {
        expect($entry->work_date->toDateString())->toBeGreaterThanOrEqual($previous->start->toDateString())
            ->and($entry->work_date->toDateString())->toBeLessThanOrEqual('2026-12-05');
    }
    $perDay = Entry::selectRaw('worker_contact_id, work_date, sum(hours) as h')->groupBy('worker_contact_id', 'work_date')->get();
    expect($perDay->max('h'))->toBeLessThanOrEqual(16);
});

it('renders the overview for the Treasurer and has unapproved hours to report', function () {
    $this->seed(WorkHoursSeeder::class);

    $current = app(PeriodCalendar::class)->containing('2026-12-05');
    $treasurer = Contact::where('email', 'finance-team@example.test')->firstOrFail();

    $this->actingAs($treasurer)->get('/work-hours/periods/'.$current->key())->assertOk();
    $this->actingAs($treasurer)->get('/work-hours')->assertOk();
    $this->actingAs($treasurer)->get('/work-hours/board')->assertOk();
    expect(UnapprovedTasks::for($current)['total'])->toBeGreaterThan(0);
});

it('adds nothing when run a second time', function () {
    $this->seed(WorkHoursSeeder::class);
    $counts = [Project::count(), Task::count(), Entry::count(), PolicyVersionSetting::count(), BoardJob::count()];

    $this->seed(WorkHoursSeeder::class);

    expect([Project::count(), Task::count(), Entry::count(), PolicyVersionSetting::count(), BoardJob::count()])->toBe($counts);
});

it('exempts every current resident a current carer looks after, and never counts them among the workers', function () {
    $this->seed(WorkHoursSeeder::class);

    $looked = CarerLink::query()->current()->pluck('contact_id')->unique();
    $resident = Occupancy::query()->whereNull('moved_out')->whereNull('withdrawn_at')->pluck('contact_id');
    $children = $looked->intersect($resident);

    expect($children)->not->toBeEmpty()
        ->and(Exemption::where('decision_ref', 'Child')->where('share', 1)->whereNull('to_date')->pluck('contact_id')->sort()->values()->all())
        ->toBe($children->sort()->values()->all())
        ->and(Entry::whereIn('worker_contact_id', $children)->count())->toBe(0);
});

it('has the made-up housing co-op pool its two lots from the policy\'s first day, and the overview says so', function () {
    $this->seed(WorkHoursSeeder::class);

    $org = Contact::where('organisation_name', 'Made-up Housing Co-op')->firstOrFail();
    $deal = OrgDeal::current()->where('contact_id', $org->id)->sole();
    expect($deal->pools)->toBeTrue()
        ->and($deal->from_date->toDateString())->toBe('2016-07-01')
        ->and($deal->decision_ref)->not->toBe('');
    expect(LotOwner::query()->where('contact_id', $org->id)->count())->toBe(2);

    $calendar = app(PeriodCalendar::class);
    $period = $calendar->containing('2026-12-05');
    $rules = WorkHoursRules::forPeriod($period, app(PolicySettings::class));
    $overview = (new ObligationCalculator($rules))->overview(app(PeriodFactsReader::class)->read($period, $calendar));

    $pooled = collect($overview->lots)->filter(fn ($line) => collect($line->notes)->contains(fn ($n) => $n->kind === NoteKind::OrganisationPooled));
    expect($pooled)->toHaveCount(2);
});
