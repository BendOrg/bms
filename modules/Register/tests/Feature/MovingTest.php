<?php

use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Occupancy\Moves;
use Modules\Register\Occupancy\WhoLivesWhere;
use Tests\Support\PolicyFixture;

function moMovingUser(string $level): Contact
{
    $user = Contact::factory()->inGroup($level)->create();
    test()->actingAs($user);

    return $user;
}

function moMovingRolesOwing(string $value = 'owner,tenant,family', string $from = '2026-01-01'): void
{
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => $value], $from);
}

function moBendToday(): string
{
    return now()->timezone('Australia/Sydney')->toDateString();
}

function moNewPersonForm(array $over = []): array
{
    return array_merge([
        'contact_id' => '',
        'first_name' => 'Made-up',
        'last_name' => 'Neighbour',
        'email' => 'made-up@example.test',
        'phone' => '0400 000 000',
        'role' => 'tenant',
        'moved_in' => '2026-02-01',
    ], $over);
}

it('lets the secretary and the treasurer move a new person in, with two audit entries', function (string $level) {
    moMovingRolesOwing();
    moMovingUser($level);
    $household = Household::factory()->create();

    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm())
        ->assertRedirect("/register/lots/{$household->lot_id}")->assertSessionHasNoErrors();

    $person = Contact::query()->where('last_name', 'Neighbour')->sole();
    $occupancy = Occupancy::query()->sole();
    expect($person->email)->toBe('made-up@example.test')
        ->and($occupancy->contact_id)->toBe($person->id)
        ->and($occupancy->household_id)->toBe($household->id)
        ->and($occupancy->role)->toBe('tenant')
        ->and($occupancy->moved_in->toDateString())->toBe('2026-02-01')
        ->and($occupancy->moved_out)->toBeNull();
    expect(AuditEntry::query()->where('action', 'create')->where('subject_type', $person->getMorphClass())->where('subject_id', $person->id)->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'create')->where('subject_type', $occupancy->getMorphClass())->count())->toBe(1);
})->with(['admin-team', 'finance-team']);

it('moves an existing person in without making a second person', function () {
    moMovingRolesOwing();
    moMovingUser('admin-team');
    $household = Household::factory()->create();
    $person = Contact::factory()->create();

    $this->post("/register/households/{$household->id}/move-in", ['contact_id' => $person->id, 'role' => 'owner', 'moved_in' => '2026-02-01', 'expected_until' => '2026-03-01'])
        ->assertSessionHasNoErrors();

    expect(Contact::query()->where('id', '!=', auth()->id())->count())->toBe(1)
        ->and(Occupancy::query()->sole()->contact_id)->toBe($person->id)
        ->and(Occupancy::query()->sole()->expected_until->toDateString())->toBe('2026-03-01');
});

it('keeps the convenor and the auditor out of moving in', function (string $level) {
    moMovingRolesOwing();
    moMovingUser($level);
    $household = Household::factory()->create();

    $this->get("/register/households/{$household->id}/move-in")->assertForbidden();
    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm())->assertForbidden();
    expect(Occupancy::query()->count())->toBe(0)->and(Contact::query()->where('email', 'made-up@example.test')->exists())->toBeFalse();
})->with(['convenors', 'auditors']);

it('keeps the move-out form from a convenor and an auditor', function (string $level) {
    moMovingUser($level);
    $occupancy = Occupancy::factory()->create(['role' => 'tenant']);

    $this->get("/register/occupancies/{$occupancy->id}/move-out")->assertForbidden();
    $this->post("/register/occupancies/{$occupancy->id}/move-out", ['moved_out' => moBendToday()])->assertForbidden();
    expect($occupancy->fresh()->moved_out)->toBeNull()->and(FinalAccount::query()->count())->toBe(0);
})->with(['convenors', 'auditors']);

it('warns when the household has no Electricity Agreement, and not when it has one', function () {
    moMovingRolesOwing();
    moMovingUser('admin-team');
    $household = Household::factory()->create();

    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertSee('no current Electricity Agreement');

    // Signed by the resident who receives the household's bills.
    $payer = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant']);
    PolicySignature::factory()->create(['household_id' => $household->id, 'contact_id' => $payer->contact_id]);
    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertDontSee('no current Electricity Agreement');
});

it('shows the missing-setting message on the move-in form and saves nothing', function () {
    moMovingUser('admin-team');
    $household = Household::factory()->create();

    $this->get("/register/households/{$household->id}/move-in")->assertOk()
        ->assertSee("No policy setting 'wh.roles_owing' in force on");

    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm())->assertSessionHasErrors('setting');
    expect(Occupancy::query()->count())->toBe(0)->and(Contact::query()->where('email', 'made-up@example.test')->exists())->toBeFalse();
});

it('refuses a second open occupancy of the same person in the same household', function () {
    moMovingRolesOwing();
    moMovingUser('admin-team');
    $household = Household::factory()->create();
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'moved_in' => '2026-01-01']);

    $this->post("/register/households/{$household->id}/move-in", ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2026-02-01'])
        ->assertSessionHasErrors('contact_id');
    expect(Occupancy::query()->count())->toBe(1);
});

it('needs a person or a new name, a known role and a date', function () {
    moMovingRolesOwing();
    moMovingUser('admin-team');
    $household = Household::factory()->create();

    $this->post("/register/households/{$household->id}/move-in", ['role' => 'nonsense', 'moved_in' => 'tomorrow'])
        ->assertSessionHasErrors(['first_name', 'last_name', 'role', 'moved_in']);
    expect(Occupancy::query()->count())->toBe(0);
});

it('raises exactly one final account when a tenant moves out', function () {
    moMovingUser('admin-team');
    $occupancy = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2026-01-01']);

    $this->post("/register/occupancies/{$occupancy->id}/move-out", ['moved_out' => moBendToday(), 'notes' => 'Meter read'])
        ->assertRedirect("/register/lots/{$occupancy->household->lot_id}")->assertSessionHasNoErrors();

    $final = FinalAccount::query()->sole();
    expect($occupancy->fresh()->moved_out->toDateString())->toBe(moBendToday())
        ->and($final->occupancy_id)->toBe($occupancy->id)
        ->and($final->raised_on->toDateString())->toBe(moBendToday())
        ->and($final->done_on)->toBeNull()
        ->and($final->done_by)->toBeNull()
        ->and($final->notes)->toBe('Meter read');
    expect(AuditEntry::query()->where('subject_type', $final->getMorphClass())->where('action', 'create')->count())->toBe(1);

    // Moving out twice is refused and raises nothing more.
    $this->post("/register/occupancies/{$occupancy->id}/move-out", ['moved_out' => moBendToday()])->assertStatus(404);
    expect(FinalAccount::query()->count())->toBe(1);
});

it('raises no final account when a visitor or house-sitter moves out', function (string $role) {
    moMovingUser('finance-team');
    $occupancy = Occupancy::factory()->create(['role' => $role, 'moved_in' => '2026-01-01']);

    $this->post("/register/occupancies/{$occupancy->id}/move-out", ['moved_out' => moBendToday()])->assertSessionHasNoErrors();

    expect($occupancy->fresh()->moved_out)->not->toBeNull()->and(FinalAccount::query()->count())->toBe(0);
})->with(['visitor', 'house_sitter']);

it('raises no final account for an "other" stay, and one for an "other" home (ruling K)', function () {
    moMovingUser('admin-team');
    $stay = Occupancy::factory()->create(['role' => 'other', 'moved_in' => '2026-01-01', 'expected_until' => '2027-01-01']);
    $home = Occupancy::factory()->create(['role' => 'other', 'moved_in' => '2026-01-01', 'expected_until' => null]);

    $this->get("/register/occupancies/{$stay->id}/move-out")->assertOk()->assertViewHas('needsFinalAccount', false);
    $this->get("/register/occupancies/{$home->id}/move-out")->assertOk()->assertViewHas('needsFinalAccount', true);

    $this->post("/register/occupancies/{$stay->id}/move-out", ['moved_out' => moBendToday()])->assertSessionHasNoErrors();
    expect(FinalAccount::query()->count())->toBe(0);

    $this->post("/register/occupancies/{$home->id}/move-out", ['moved_out' => moBendToday()])->assertSessionHasNoErrors();
    expect(FinalAccount::query()->sole()->occupancy_id)->toBe($home->id);
});

it('knows a stay from a home by role and expected end', function (string $role, ?string $until, bool $stay) {
    $occupancy = new Occupancy(['role' => $role, 'expected_until' => $until]);

    expect($occupancy->isStay())->toBe($stay);
})->with([
    ['visitor', null, true],
    ['house_sitter', null, true],
    ['other', '2027-01-01', true],
    ['other', null, false],
    ['tenant', '2027-01-01', false],
    ['owner', null, false],
    ['family', null, false],
]);

it('takes a move-in up to a year ahead and refuses one further, saving nothing', function () {
    moMovingRolesOwing();
    moMovingUser('admin-team');
    $household = Household::factory()->create();
    $yearAhead = now()->timezone('Australia/Sydney')->addYearNoOverflow()->toDateString();
    $tooFar = now()->timezone('Australia/Sydney')->addYearNoOverflow()->addDay()->toDateString();

    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm(['moved_in' => $tooFar]))
        ->assertSessionHasErrors(['moved_in' => "The moving-in date can be at most a year from today ({$yearAhead})."]);
    expect(Occupancy::query()->count())->toBe(0)->and(Contact::query()->where('email', 'made-up@example.test')->exists())->toBeFalse();

    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm(['moved_in' => $yearAhead]))->assertSessionHasNoErrors();
    expect(Occupancy::query()->sole()->moved_in->toDateString())->toBe($yearAhead);
});

it('refuses a move-out before the move-in or after today, saving nothing', function (string $date) {
    if ($date === 'tomorrow') {
        $date = now()->timezone('Australia/Sydney')->addDay()->toDateString();
    }
    moMovingUser('admin-team');
    $occupancy = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2026-01-10']);

    $this->from("/register/occupancies/{$occupancy->id}/move-out")
        ->post("/register/occupancies/{$occupancy->id}/move-out", ['moved_out' => $date])
        ->assertRedirect("/register/occupancies/{$occupancy->id}/move-out")
        ->assertSessionHasErrors('moved_out');

    expect($occupancy->fresh()->moved_out)->toBeNull()->and(FinalAccount::query()->count())->toBe(0);
})->with(['2026-01-09', 'tomorrow']);

it('shows the refusal message on the move-out form', function () {
    moMovingUser('admin-team');
    $occupancy = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2026-01-10']);

    $this->followingRedirects()->from("/register/occupancies/{$occupancy->id}/move-out")
        ->post("/register/occupancies/{$occupancy->id}/move-out", ['moved_out' => '2026-01-09'])
        ->assertSee('before the day they moved in');
});

it('lets someone move out of one household and into another on the same day', function () {
    moMovingRolesOwing();
    moMovingUser('admin-team');
    $person = Contact::factory()->create();
    $old = Household::factory()->create();
    $new = Household::factory()->create();
    $occupancy = Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $old->id, 'role' => 'tenant', 'moved_in' => '2026-01-01']);
    $today = moBendToday();

    $this->post("/register/occupancies/{$occupancy->id}/move-out", ['moved_out' => $today])->assertSessionHasNoErrors();
    $this->post("/register/households/{$new->id}/move-in", ['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => $today])->assertSessionHasNoErrors();

    expect(Occupancy::query()->count())->toBe(2);
    $where = new WhoLivesWhere;
    expect($where->householdsOf($person, now())->pluck('id')->all())->toBe([$new->id]);
});

it('builds the role help from the setting in force, and follows a change of the setting', function () {
    moMovingUser('residents');
    moMovingRolesOwing('owner,tenant');

    $this->get('/register/role-help?role=family')->assertOk()->assertSee('is not responsible for work hours');
    $this->get('/register/role-help?role=tenant')->assertOk()->assertSee('is responsible for work hours');
    $this->get('/register/role-help?role=other')->assertOk()->assertSee('whoever keeps the register will check what applies');

    moMovingRolesOwing('owner,tenant,family', '2026-06-01');
    $this->travelTo(now()->timezone('Australia/Sydney')->setDate(2026, 12, 3));
    $this->get('/register/role-help?role=family')->assertOk()->assertSee('is responsible for work hours')->assertDontSee('is not responsible');
});

it('says what is missing in the role help when no setting is in force', function () {
    moMovingUser('residents');

    $this->get('/register/role-help?role=tenant')->assertOk()->assertSee("No policy setting 'wh.roles_owing'");
});

it('turns away an unknown role in the role help', function () {
    moMovingUser('residents');
    moMovingRolesOwing();

    $this->get('/register/role-help?role=nonsense')->assertStatus(422);
});

it('builds the role help from the move-in date, not today', function () {
    moMovingUser('residents');
    moMovingRolesOwing('owner', '2027-01-01');
    moMovingRolesOwing('owner,tenant', '2027-06-01');

    $this->get('/register/role-help?role=tenant&moved_in=2027-03-01')->assertOk()->assertSee('is not responsible for work hours');
    $this->get('/register/role-help?role=tenant&moved_in=2027-06-01')->assertOk()->assertSee('is responsible for work hours')->assertDontSee('is not responsible');
    $this->get('/register/role-help?role=tenant&moved_in=2028-01-01')->assertOk()->assertSee('is responsible for work hours')->assertDontSee('is not responsible');
    // Before the first version, and with no date (today), the first version's roles apply.
    $this->get('/register/role-help?role=tenant&moved_in=2019-03-15')->assertOk()->assertSee('is not responsible for work hours');
    $this->get('/register/role-help?role=tenant&moved_in=')->assertOk()->assertSee('is not responsible for work hours');
    $this->get('/register/role-help?role=tenant&moved_in=not-a-date')->assertStatus(422);
});

it('records a move-in from before the first Work Contributions version, reading the roles on its start', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing('owner,tenant', '2027-07-01');
    $household = Household::factory()->create();

    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertDontSee('No policy setting');

    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm(['moved_in' => '2019-03-15']))
        ->assertSessionHasNoErrors();
    expect(Occupancy::query()->sole()->moved_in->toDateString())->toBe('2019-03-15');
});

it('still stops a move-in when no Work Contributions version exists at all', function () {
    moMovingUser('admin-team');
    $household = Household::factory()->create();

    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm(['moved_in' => '2019-03-15']))
        ->assertSessionHasErrors(['setting' => "No policy setting 'wh.roles_owing' in force on 2019-03-15. Add it in a version of its policy under Policies."]);
    expect(Occupancy::query()->count())->toBe(0);
});

it('pre-renders the role help for the role that was submitted, after an error', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing('owner,tenant');
    $household = Household::factory()->create();

    $this->followingRedirects()->from("/register/households/{$household->id}/move-in")
        ->post("/register/households/{$household->id}/move-in", moNewPersonForm(['role' => 'family', 'first_name' => '']))
        ->assertSee('Family member or partner of someone living here; this person is not responsible for work hours.')
        ->assertDontSee('Rents a home here');
});

it('asks for the role help with the chosen move-in date', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing();
    $household = Household::factory()->create();

    $this->get("/register/households/{$household->id}/move-in")
        ->assertOk()
        ->assertSee("hx-include=\"[name='moved_in']\"", false)
        ->assertSee("hx-include=\"[name='role']\"", false);
});

/** The agency of that name, made once and linked to an ownership elsewhere, so it is on the list. */
function moMovingAgency(string $name, ?string $address = null): Contact
{
    $found = Contact::query()->where('organisation_name', $name)->first();
    if ($found !== null) {
        return $found;
    }
    $agency = Contact::factory()->organisation($name)->create(['first_name' => '', 'last_name' => '', 'address_for_service' => $address]);
    LotOwner::factory()->create(['agent_contact_id' => $agency->id]);

    return $agency;
}

it('records the household agent from the moving-in date when a tenant moves in', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing();
    $household = Household::factory()->create();

    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm(['role' => 'tenant', 'moved_in' => '2027-02-01', 'household_agency' => (string) moMovingAgency('Bellingen Realty')->id]))
        ->assertSessionHasNoErrors();

    $records = HouseholdAgent::query()->where('household_id', $household->id)->get();
    expect($records)->toHaveCount(1)
        ->and($records->first()->agency->organisation_name)->toBe('Bellingen Realty')
        ->and($records->first()->applies_from->toDateString())->toBe('2027-02-01');
});

it('refuses a household agent on move-in when the household already has one', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing();
    $household = Household::factory()->create();
    app(Moves::class)->recordHouseholdAgent($household, moMovingAgency('First Realty'), '2020-01-01');

    $this->from("/register/households/{$household->id}/move-in")
        ->post("/register/households/{$household->id}/move-in", moNewPersonForm(['role' => 'tenant', 'moved_in' => '2027-02-01', 'household_agency' => (string) moMovingAgency('Second Realty')->id]))
        ->assertSessionHasErrors(['household_agency' => 'This household already has a managing agent. Change it on the lot page.']);

    expect(HouseholdAgent::query()->where('household_id', $household->id)->count())->toBe(1)
        ->and(Occupancy::query()->where('household_id', $household->id)->exists())->toBeFalse();
});

it('offers the field and records the agent when the household\'s latest record is a "none"', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing();
    $household = Household::factory()->create();
    app(Moves::class)->recordHouseholdAgent($household, moMovingAgency('Old Realty'), '2020-01-01');
    app(Moves::class)->recordHouseholdAgent($household, null, '2021-01-01');

    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertSee('name="household_agency"', false);
    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm(['role' => 'tenant', 'moved_in' => '2027-02-01', 'household_agency' => (string) moMovingAgency('New Realty')->id]))
        ->assertSessionHasNoErrors();
    expect($household->fresh(['agents.agency'])->agentOn('2027-02-01')->agency->organisation_name)->toBe('New Realty');
});

it('refuses a household agent on move-in when a "none" record already has that date', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing();
    $household = Household::factory()->create();
    app(Moves::class)->recordHouseholdAgent($household, null, '2027-02-01');

    $this->from("/register/households/{$household->id}/move-in")
        ->post("/register/households/{$household->id}/move-in", moNewPersonForm(['role' => 'tenant', 'moved_in' => '2027-02-01', 'household_agency' => (string) moMovingAgency('New Realty')->id]))
        ->assertSessionHasErrors('household_agency');
    expect(Occupancy::query()->where('household_id', $household->id)->exists())->toBeFalse();
});

it('records the household agent for a family move-in too', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing();
    $household = Household::factory()->create();

    $this->post("/register/households/{$household->id}/move-in", moNewPersonForm(['role' => 'family', 'moved_in' => '2027-02-01', 'household_agency' => (string) moMovingAgency('Family Realty')->id]))
        ->assertSessionHasNoErrors();
    expect($household->fresh(['agents.agency'])->agentOn('2027-02-01')->agency->organisation_name)->toBe('Family Realty');
});

it('shows the role help on the lot page by click, tap or keyboard, not only on hover (#229)', function () {
    moMovingUser('admin-team');
    moMovingRolesOwing('owner,tenant');
    $occupancy = Occupancy::factory()->create(['role' => 'family', 'moved_in' => '2026-01-01']);

    $html = $this->followingRedirects()->get("/register/lots/{$occupancy->household->lot_id}")->assertOk()
        ->assertSee('(no work hours)')
        ->assertSeeInOrder(['<details data-print-closed', '<summary', 'aria-label="What this role means"', 'Family member or partner of someone living here; this person is not responsible for work hours.', '</details>'], false)
        ->getContent();

    expect($html)->not->toContain('title="Family member');
});
