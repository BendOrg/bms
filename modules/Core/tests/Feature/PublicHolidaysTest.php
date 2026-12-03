<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Calendar\PublicHolidays;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\PublicHoliday;

uses(RefreshDatabase::class);

function holidayUser(AccessLevel $level): User
{
    $user = User::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

function australiaDay(): array
{
    return ['holiday_date' => '2027-01-26', 'name' => 'Australia Day', 'note' => 'Observed on the day'];
}

it('makes a date a holiday once a line is added, and audits it', function () {
    holidayUser(AccessLevel::Treasurer);
    $holidays = app(PublicHolidays::class);
    expect($holidays->isHoliday(CarbonImmutable::parse('2027-01-26')))->toBeFalse();

    $this->post('/holidays', australiaDay())->assertRedirect('/holidays')->assertSessionHasNoErrors();

    $line = PublicHoliday::query()->firstOrFail();
    expect($line->name)->toBe('Australia Day')->and($line->holiday_date->toDateString())->toBe('2027-01-26');
    expect($holidays->isHoliday(CarbonImmutable::parse('2027-01-26 15:30')))->toBeTrue();
    expect($holidays->isHoliday(CarbonImmutable::parse('2027-01-27')))->toBeFalse();
    $entry = AuditEntry::query()->where('action', 'create')->where('subject_type', $line->getMorphClass())->firstOrFail();
    expect($entry->module)->toBe('core');
});

it('refuses a second current line for the same date, until the first is withdrawn', function () {
    holidayUser(AccessLevel::Bookkeeper);
    $this->post('/holidays', australiaDay())->assertSessionHasNoErrors();

    $this->post('/holidays', ['holiday_date' => '2027-01-26', 'name' => 'Again'])->assertSessionHasErrors('holiday_date');
    expect(PublicHoliday::query()->count())->toBe(1);

    PublicHoliday::query()->firstOrFail()->withdraw('Wrong');
    $this->post('/holidays', ['holiday_date' => '2027-01-26', 'name' => 'Again'])->assertSessionHasNoErrors();
    expect(PublicHoliday::query()->count())->toBe(2);
});

it('withdraws a line with a reason, making the date a business day again', function () {
    holidayUser(AccessLevel::Treasurer);
    $this->post('/holidays', australiaDay());
    $line = PublicHoliday::query()->firstOrFail();

    $this->patch("/holidays/{$line->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    expect(app(PublicHolidays::class)->isHoliday(CarbonImmutable::parse('2027-01-26')))->toBeTrue();

    $this->patch("/holidays/{$line->id}/withdraw", ['reason' => 'Entered twice'])->assertRedirect('/holidays');
    expect(app(PublicHolidays::class)->isHoliday(CarbonImmutable::parse('2027-01-26')))->toBeFalse();
    expect(AuditEntry::query()->where('action', 'withdraw')->count())->toBe(1);

    $this->patch("/holidays/{$line->id}/withdraw", ['reason' => 'again'])->assertStatus(422);
});

it('refuses edits to a line other than its withdrawal', function () {
    $line = PublicHoliday::query()->create(australiaDay());

    expect(fn () => $line->update(['name' => 'Changed']))->toThrow(LogicException::class);
    expect(fn () => $line->delete())->toThrow(LogicException::class);
});

it('refuses bad input', function (array $over, string $field) {
    holidayUser(AccessLevel::Treasurer);

    $this->post('/holidays', array_merge(australiaDay(), $over))->assertSessionHasErrors($field);
    expect(PublicHoliday::query()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'long name' => [['name' => str_repeat('a', 81)], 'name'],
    'long note' => [['note' => str_repeat('a', 161)], 'note'],
    'bad date' => [['holiday_date' => 'soon'], 'holiday_date'],
    'no date' => [['holiday_date' => ''], 'holiday_date'],
]);

it('lets any logged-in user read the page, but only treasurer and bookkeeper change it', function (AccessLevel $level, bool $canChange) {
    $line = PublicHoliday::query()->create(australiaDay());
    holidayUser($level);

    $this->get('/holidays')->assertOk()->assertSee('Australia Day');
    $this->post('/holidays', ['holiday_date' => '2027-04-25', 'name' => 'Anzac Day'])->assertStatus($canChange ? 302 : 403);
    $this->patch("/holidays/{$line->id}/withdraw", ['reason' => 'x'])->assertStatus($canChange ? 302 : 403);
})->with([
    'neighbour' => [AccessLevel::Neighbour, false],
    'auditor' => [AccessLevel::Auditor, false],
    'treasurer' => [AccessLevel::Treasurer, true],
    'bookkeeper' => [AccessLevel::Bookkeeper, true],
]);

it('sends a guest to the log-in page', function () {
    $this->get('/holidays')->assertRedirect('/login');
    $this->post('/holidays', australiaDay())->assertRedirect('/login');
});

it('links to the holidays page from the policy settings page', function () {
    holidayUser(AccessLevel::Treasurer);

    $this->get('/settings')->assertSee('href="/holidays"', false);
});

it('knows business days: not weekends, not current holidays', function () {
    PublicHoliday::query()->create(australiaDay());
    $withdrawn = PublicHoliday::query()->create(['holiday_date' => '2027-01-27', 'name' => 'Mistake']);
    $withdrawn->withdraw('Wrong');
    $holidays = app(PublicHolidays::class);

    expect($holidays->isBusinessDay(CarbonImmutable::parse('2027-01-22')))->toBeTrue()   // Friday
        ->and($holidays->isBusinessDay(CarbonImmutable::parse('2027-01-23')))->toBeFalse() // Saturday
        ->and($holidays->isBusinessDay(CarbonImmutable::parse('2027-01-24')))->toBeFalse() // Sunday
        ->and($holidays->isBusinessDay(CarbonImmutable::parse('2027-01-26')))->toBeFalse() // holiday
        ->and($holidays->isBusinessDay(CarbonImmutable::parse('2027-01-27')))->toBeTrue(); // withdrawn line
});

it('adds business days, skipping weekends and holidays', function () {
    $holidays = app(PublicHolidays::class);
    $friday = CarbonImmutable::parse('2027-01-22');

    expect($holidays->addBusinessDays($friday, 1)->toDateString())->toBe('2027-01-25');

    PublicHoliday::query()->create(australiaDay());
    expect($holidays->addBusinessDays($friday, 1)->toDateString())->toBe('2027-01-25')
        ->and($holidays->addBusinessDays(CarbonImmutable::parse('2027-01-25'), 1)->toDateString())->toBe('2027-01-27')
        ->and($holidays->addBusinessDays($friday, 2)->toDateString())->toBe('2027-01-27')
        ->and($holidays->addBusinessDays($friday, 3)->toDateString())->toBe('2027-01-28');
});

it('returns the start date for zero days, as an immutable date, and refuses negative days', function () {
    $holidays = app(PublicHolidays::class);
    $saturday = Carbon\Carbon::parse('2027-01-23 10:00');

    $result = $holidays->addBusinessDays($saturday, 0);
    expect($result)->toBeInstanceOf(CarbonImmutable::class)->and($result->toDateString())->toBe('2027-01-23');
    expect(fn () => $holidays->addBusinessDays($saturday, -1))->toThrow(InvalidArgumentException::class);
});

it('starts counting from a weekend or a holiday', function () {
    PublicHoliday::query()->create(australiaDay());
    $holidays = app(PublicHolidays::class);

    expect($holidays->addBusinessDays(CarbonImmutable::parse('2027-01-23'), 1)->toDateString())->toBe('2027-01-25')
        ->and($holidays->addBusinessDays(CarbonImmutable::parse('2027-01-26'), 1)->toDateString())->toBe('2027-01-27');
});

it('compares in Sydney time: a UTC instant is read as its Sydney date', function () {
    PublicHoliday::query()->create(australiaDay());
    $holidays = app(PublicHolidays::class);

    expect($holidays->isHoliday(CarbonImmutable::parse('2027-01-25 22:00', 'UTC')))->toBeTrue()   // 26 Jan 09:00 Sydney
        ->and($holidays->isHoliday(CarbonImmutable::parse('2027-01-26 15:00', 'UTC')))->toBeFalse() // 27 Jan 02:00 Sydney
        ->and($holidays->isBusinessDay(CarbonImmutable::parse('2027-01-22 14:00', 'UTC')))->toBeFalse(); // Saturday in Sydney
});

it('adds business days from a UTC input, returning Sydney time, without touching a mutable input', function () {
    PublicHoliday::query()->create(australiaDay());
    $holidays = app(PublicHolidays::class);
    $input = Carbon\Carbon::parse('2027-01-21 20:00', 'UTC'); // Friday 22 Jan 07:00 Sydney

    $result = $holidays->addBusinessDays($input, 1);
    expect($result->toDateString())->toBe('2027-01-25')->and($result->timezoneName)->toBe('Australia/Sydney');
    $holidays->isHoliday($input);
    $holidays->isBusinessDay($input);
    expect($input->toDateTimeString())->toBe('2027-01-21 20:00:00')->and($input->timezoneName)->toBe('UTC');

    $zero = $holidays->addBusinessDays($input, 0);
    expect($zero->toDateString())->toBe('2027-01-22')->and($zero->timezoneName)->toBe('Australia/Sydney');
});

it('skips a Friday holiday followed by a Monday holiday', function () {
    PublicHoliday::query()->create(['holiday_date' => '2026-12-25', 'name' => 'Christmas Day']);
    PublicHoliday::query()->create(['holiday_date' => '2026-12-28', 'name' => 'Boxing Day (observed)']);

    expect(app(PublicHolidays::class)->addBusinessDays(CarbonImmutable::parse('2026-12-24'), 1)->toDateString())->toBe('2026-12-29');
});

it('records who withdrew a line and why', function () {
    $treasurer = holidayUser(AccessLevel::Treasurer);
    $line = PublicHoliday::query()->create(australiaDay());

    $this->patch("/holidays/{$line->id}/withdraw", ['reason' => '  Entered twice  ']);

    $line->refresh();
    expect($line->withdrawal_reason)->toBe('Entered twice')->and($line->withdrawn_by)->toBe($treasurer->id);
});
