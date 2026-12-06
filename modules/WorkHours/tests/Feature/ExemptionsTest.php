<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    RulesFixture::save(['wh.hours_per_period' => '24']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Contact, 1: Person} */
function exTenant(): array
{
    $user = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $record = Person::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'details_confirmed_at' => now(), 'birth_date' => '1980-01-01']);
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    Occupancy::factory()->create(['person_id' => $record->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    return [$user, $record];
}

function exPost(Person $person, array $over = []): array
{
    return $over + ['person_id' => $person->id, 'from' => '2027-01-01', 'to' => '', 'share' => '0.5', 'decision_ref' => 'CC 3 Mar 2027'];
}

it('lets the Secretary add a half exemption and the person\'s owed hours halve', function () {
    [$neighbour, $person] = exTenant();
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();

    $this->actingAs($neighbour)->get('/work-hours')->assertSee('0 of 24');

    $this->actingAs($secretary)->post('/work-hours/exemptions', exPost($person))->assertRedirect('/work-hours/exemptions');

    $row = Exemption::first();
    expect($row->person_id)->toBe($person->id)->and($row->share)->toBe(0.5)->and($row->decision_ref)->toBe('CC 3 Mar 2027');
    $this->actingAs($neighbour)->get('/work-hours')->assertSee('0 of 12');
});

it('refuses a share of 0 or 1.5, a missing or long decision, and a last day before the first', function (array $over, string $field) {
    [, $person] = exTenant();
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();

    $this->actingAs($secretary)->post('/work-hours/exemptions', exPost($person, $over))->assertSessionHasErrors($field);
    expect(Exemption::count())->toBe(0);
})->with([
    'share zero' => [['share' => '0'], 'share'],
    'share over one' => [['share' => '1.5'], 'share'],
    'share rounding to 0' => [['share' => '0.004'], 'share'],
    'share of a thousandth' => [['share' => '0.001'], 'share'],
    'share with three decimals' => [['share' => '0.555'], 'share'],
    'no decision' => [['decision_ref' => ''], 'decision_ref'],
    'decision too long' => [['decision_ref' => str_repeat('x', 81)], 'decision_ref'],
    'to before from' => [['from' => '2027-02-01', 'to' => '2027-01-31'], 'to'],
]);

it('accepts a full exemption of one day and a decision of 80 characters', function () {
    [, $person] = exTenant();
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();

    $this->actingAs($secretary)->post('/work-hours/exemptions', exPost($person, ['share' => '1', 'to' => '2027-01-01', 'decision_ref' => str_repeat('x', 80)]))
        ->assertSessionHasNoErrors();
    expect(Exemption::count())->toBe(1);
});

it('lets the Auditor read the page but not add or withdraw', function () {
    [, $person] = exTenant();
    $exemption = Exemption::factory()->create(['person_id' => $person->id]);
    $auditor = Contact::factory()->level(AccessLevel::Auditor)->create();

    $this->actingAs($auditor)->get('/work-hours/exemptions')->assertOk();
    $this->actingAs($auditor)->post('/work-hours/exemptions', exPost($person))->assertForbidden();
    $this->actingAs($auditor)->post('/work-hours/exemptions/'.$exemption->id.'/withdraw', ['reason' => 'x'])->assertForbidden();
});

it('shows a Neighbour nothing', function () {
    [$neighbour] = exTenant();

    $this->actingAs($neighbour)->get('/work-hours/exemptions')->assertForbidden();
    $this->actingAs($neighbour)->post('/work-hours/exemptions', [])->assertForbidden();
});

it('lists the decision, escapes it, and hides the form from the Auditor', function () {
    [, $person] = exTenant();
    Exemption::factory()->create(['person_id' => $person->id, 'decision_ref' => '<b>CC 9</b>']);
    $auditor = Contact::factory()->level(AccessLevel::Auditor)->create();
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();

    $this->actingAs($auditor)->get('/work-hours/exemptions')->assertOk()
        ->assertSee($person->name())->assertSee('&lt;b&gt;CC 9&lt;/b&gt;', false)->assertDontSee('Add an exemption');
    $this->actingAs($treasurer)->get('/work-hours/exemptions')->assertOk()->assertSee('Add an exemption')->assertSee('Never write the reason');
});

it('withdraws an exemption with a reason, keeps it listed struck through, and restores the owed hours', function () {
    [$neighbour, $person] = exTenant();
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $exemption = Exemption::factory()->create(['person_id' => $person->id, 'share' => 0.5]);

    $this->actingAs($neighbour)->get('/work-hours')->assertSee('0 of 12');

    $this->actingAs($treasurer)->post('/work-hours/exemptions/'.$exemption->id.'/withdraw', [])->assertSessionHasErrors('reason');
    $this->actingAs($treasurer)->post('/work-hours/exemptions/'.$exemption->id.'/withdraw', ['reason' => 'Entered for the wrong person'])
        ->assertRedirect('/work-hours/exemptions');

    expect($exemption->fresh()->withdrawn_at)->not->toBeNull();
    $this->actingAs($treasurer)->get('/work-hours/exemptions')->assertSee('Entered for the wrong person')->assertSee('line-through');
    $this->actingAs($neighbour)->get('/work-hours')->assertSee('0 of 24');
});

it('refuses to withdraw twice without a server error', function () {
    [, $person] = exTenant();
    $treasurer = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $exemption = Exemption::factory()->create(['person_id' => $person->id]);
    $exemption->withdraw('Wrong');

    $this->actingAs($treasurer)->post('/work-hours/exemptions/'.$exemption->id.'/withdraw', ['reason' => 'Again'])
        ->assertRedirect('/work-hours/exemptions');
});

it('asks for what was wrong with the entry, never the reason for the exemption, when withdrawing', function () {
    [, $person] = exTenant();
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();
    $this->actingAs($secretary)->post('/work-hours/exemptions', exPost($person));

    $this->actingAs($secretary)->get('/work-hours/exemptions')
        ->assertSee('placeholder="What was wrong with the entry (no personal reasons)"', false)
        ->assertSee('When withdrawing, say what was wrong with the entry, never the reason for the exemption.')
        ->assertDontSee('placeholder="Why"', false);
});

it('accepts a share of 0.01 and of 1, and says what a share must be', function () {
    [, $person] = exTenant();
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();

    $this->actingAs($secretary)->post('/work-hours/exemptions', exPost($person, ['share' => '0.01']))->assertSessionHasNoErrors();
    $this->actingAs($secretary)->post('/work-hours/exemptions', exPost($person, ['share' => '1', 'from' => '2027-03-01']))->assertSessionHasNoErrors();
    $this->actingAs($secretary)->post('/work-hours/exemptions', exPost($person, ['share' => '0.004']))
        ->assertSessionHasErrors(['share' => 'The share must be between 0.01 and 1, with at most two decimals.']);

    expect(Exemption::query()->orderBy('id')->pluck('share')->all())->toBe([0.01, 1.0]);
});
