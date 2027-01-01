<?php

use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\PolicyDrafts;
use Modules\Core\Policies\PolicyRegistry;
use Modules\WorkHours\Models\WhPeriod;
use Modules\WorkHours\Obligations\LatestPeriodStart;
use Modules\WorkHours\Settings\WorkHoursSettings;
use Tests\Support\PolicyFixture;

function ppcPatternCheck(string $months, string $starts, string $from, ?PolicyVersion $inForce, bool $isFirst = false): ?string
{
    return WorkHoursSettings::draftCheck()(['wh.period_months' => $months, 'wh.period_starts' => $starts], $from, $inForce, $isFirst);
}

function ppcSixMonthVersion(): PolicyVersion
{
    return PolicyFixture::accept('work-contributions', ['wh.period_months' => '6', 'wh.period_starts' => '1,7'], '2016-07-01');
}

it('passes six months with starts 1,7', function () {
    expect(ppcPatternCheck('6', '1,7', '2027-03-15', ppcSixMonthVersion()))->toBeNull();
});

it('refuses six months with starts 1,4', function () {
    expect(ppcPatternCheck('6', '1,4', '2027-01-01', null))->not->toBeNull();
});

it('refuses starts that are not evenly spaced, repeated, or out of range', function (string $months, string $starts) {
    expect(ppcPatternCheck($months, $starts, '2027-01-01', null))->not->toBeNull();
})->with([['6', '1,5'], ['6', '1,1,7,7'], ['3', '1,7'], ['6', '0,6'], ['6', '']]);

it('refuses a length that does not divide the year', function (string $months) {
    expect(ppcPatternCheck($months, '1,7', '2027-01-01', null))->not->toBeNull();
})->with(['5', '0', 'abc', '']);

it('passes twelve months with start 1', function () {
    expect(ppcPatternCheck('12', '1', '2027-01-01', null))->toBeNull();
});

it('lets six months become three from a date that starts a period under both patterns', function () {
    $old = ppcSixMonthVersion();

    expect(ppcPatternCheck('3', '1,4,7,10', '2027-07-01', $old))->toBeNull();
});

it('refuses that change from a date inside a six-month period', function () {
    $old = ppcSixMonthVersion();

    expect(ppcPatternCheck('3', '1,4,7,10', '2027-04-01', $old))->toContain('first day of a period');
});

it('refuses a pattern change dated on or before the latest stored period start', function () {
    $old = ppcSixMonthVersion();
    app()->bind(LatestPeriodStart::class, fn () => new class extends LatestPeriodStart
    {
        public function __invoke(): ?string
        {
            return '2027-07-01';
        }
    });

    expect(ppcPatternCheck('3', '1,4,7,10', '2027-07-01', $old))->toBe('A period starting on 2027-07-01 already uses the version in force then. Choose a start date after 2027-07-01.')
        ->and(ppcPatternCheck('3', '1,4,7,10', '2028-01-01', $old))->toBeNull();
});

it('refuses a first version that does not start on a period start, and passes one that does', function () {
    expect(ppcPatternCheck('6', '1,7', '2016-11-19', null, true))->toContain('first day of a period')
        ->and(ppcPatternCheck('6', '1,7', '2016-07-01', null, true))->toBeNull();
});

it('is wired to the Work Contributions Policy', function () {
    expect(app(PolicyRegistry::class)->find('work-contributions')->draftCheck)->not->toBeNull();
});

function ppcFields(string $from): array
{
    return ['adopted_on' => '2026-12-01', 'adopted_by' => 'CC', 'in_effect_from' => $from, 'note' => 'Decision'];
}

function ppcValues(string $months, string $starts): array
{
    return array_merge([], [
        'wh.period_months' => $months, 'wh.period_starts' => $starts,
        'wh.hours_per_period' => '20', 'wh.hours_per_vacant_lot_period' => '10', 'wh.vacant_lot_owners_owing' => 'one', 'wh.rate_per_hour' => '25',
        'wh.roles_owing' => 'owner', 'wh.cutoff_days' => '', 'wh.max_hours_per_day' => '12', 'wh.paper_sheet_log_days' => '7', 'wh.member_tasks_approved' => 'yes',
        'wh.carry_over' => 'none', 'wh.household_offset' => 'yes', 'wh.bill_to' => 'lot_owner', 'wh.org_billing' => 'shortfall',
        'wh.org_rate' => '', 'wh.org_passon' => 'none', 'wh.org_passon_to' => 'the group', 'wh.alt_currency_name' => '', 'wh.billing_on' => 'yes',
    ]);
}

it('checks a draft against the next accepted version, on draft and on accept', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $drafts = app(PolicyDrafts::class);
    $author = Contact::factory()->inGroup('finance-team')->create();
    $reviewer = Contact::factory()->inGroup('admin-team')->create();
    $policy = app(PolicyRegistry::class)->row('work-contributions');
    PolicyFixture::accept('work-contributions', ppcValues('6', '1,7'), '2026-07-01');
    PolicyFixture::accept('work-contributions', ppcValues('6', '1,7'), '2027-07-01');

    // 12 months, start 1: 2027-07-01 is no longer a period start.
    try {
        $drafts->draft($policy, ppcFields('2027-01-01'), ppcValues('12', '1'), null, $author);
        $this->fail('Expected a refusal.');
    } catch (ValidationException $e) {
        expect($e->errors()['draft'][0])->toContain('Version 2');
    }

    // Same pattern as the next version: fine.
    $same = $drafts->draft($policy, ppcFields('2027-01-01'), ppcValues('6', '1,7'), null, $author);
    $drafts->accept($same, $reviewer);
    expect($same->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('passes a quarterly draft in front of a six-month version, since 2027-07-01 starts both', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $drafts = app(PolicyDrafts::class);
    $author = Contact::factory()->inGroup('finance-team')->create();
    $policy = app(PolicyRegistry::class)->row('work-contributions');
    PolicyFixture::accept('work-contributions', ppcValues('6', '1,7'), '2026-07-01');
    PolicyFixture::accept('work-contributions', ppcValues('6', '1,7'), '2027-07-01');

    $v = $drafts->draft($policy, ppcFields('2027-01-01'), ppcValues('3', '1,4,7,10'), null, $author);
    expect($v->status)->toBe(PolicyVersion::DRAFT);
});

it('checks the next version again on accept', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $drafts = app(PolicyDrafts::class);
    $author = Contact::factory()->inGroup('finance-team')->create();
    $reviewer = Contact::factory()->inGroup('admin-team')->create();
    $policy = app(PolicyRegistry::class)->row('work-contributions');

    PolicyFixture::accept('work-contributions', ppcValues('6', '1,7'), '2026-07-01');
    $v = $drafts->draft($policy, ppcFields('2027-01-01'), ppcValues('12', '1'), null, $author);
    PolicyFixture::accept('work-contributions', ppcValues('6', '1,7'), '2026-07-01');
    PolicyFixture::accept('work-contributions', ppcValues('6', '1,7'), '2027-07-01');

    expect(fn () => $drafts->accept($v, $reviewer))->toThrow(ValidationException::class);
});

it('refuses any draft, pattern changed or not, starting on or before the latest stored period, on draft and on accept', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $drafts = app(PolicyDrafts::class);
    $author = Contact::factory()->inGroup('finance-team')->create();
    $reviewer = Contact::factory()->inGroup('admin-team')->create();
    $policy = app(PolicyRegistry::class)->row('work-contributions');
    $v1 = PolicyFixture::accept('work-contributions', ppcValues('6', '1,7'), '2026-07-01');

    // Entered before the period was stored, accepted after.
    $early = $drafts->draft($policy, ppcFields('2027-07-01'), ppcValues('6', '1,7'), null, $author);
    WhPeriod::query()->forceCreate(['starts_on' => '2027-07-01', 'ends_on' => '2027-12-31', 'policy_version_id' => $v1->id]);
    $message = 'A period starting on 2027-07-01 already uses the version in force then. Choose a start date after 2027-07-01.';
    try {
        $drafts->accept($early, $reviewer);
        $this->fail('Expected a refusal.');
    } catch (ValidationException $e) {
        expect($e->errors()['draft'][0])->toBe($message);
    }
    $drafts->withdraw($early, $author, 'Superseded');

    try {
        $drafts->draft($policy, ppcFields('2027-07-01'), ppcValues('6', '1,7'), null, $author);
        $this->fail('Expected a refusal.');
    } catch (ValidationException $e) {
        expect($e->errors()['draft'][0])->toBe($message);
    }

    $later = $drafts->draft($policy, ppcFields('2027-07-02'), ppcValues('6', '1,7'), null, $author);
    $drafts->accept($later, $reviewer);
    expect($later->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('accepts a new Work Contributions draft without the retired age settings', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $drafts = app(PolicyDrafts::class);
    $author = Contact::factory()->inGroup('finance-team')->create();
    $reviewer = Contact::factory()->inGroup('admin-team')->create();
    $policy = app(PolicyRegistry::class)->row('work-contributions');
    PolicyFixture::accept('work-contributions', ppcValues('6', '1,7') + ['wh.adult_age' => '18', 'wh.exempt_from_age' => ''], '2026-07-01');

    $draft = $drafts->draft($policy, ppcFields('2027-01-01'), ppcValues('6', '1,7'), null, $author);
    $drafts->accept($draft, $reviewer);

    expect($draft->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('refuses passing on the hours worked when an organisation pays only for hours not worked (#449)', function () {
    $check = fn (string $billing, string $passOn): ?string => WorkHoursSettings::draftCheck()(['wh.org_billing' => $billing, 'wh.org_passon' => $passOn] + ppcValues('6', '1,7'), '2027-01-01', null, false);

    expect($check('shortfall', 'worked'))->toContain('brings in nothing for the hours worked')
        ->and($check('shortfall', 'none'))->toBeNull()
        ->and($check('shortfall', 'received'))->toBeNull()
        ->and($check('all_hours', 'worked'))->toBeNull();
});
