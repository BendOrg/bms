<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\Moves;
use Tests\Support\PolicyFixture;

const OT_REFUSED = 'We can&#039;t add this person here. Ask whoever keeps the register.';
const OT_TOO_MANY = 'Too many look-ups today. Try again tomorrow, or ask whoever keeps the register.';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
    $this->lot = Lot::factory()->create();
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
    $this->owner = Contact::factory()->inGroup('residents')->create();
    otOwns($this->owner, $this->lot);
});

function otOwns(Contact $person, Lot $lot, array $over = []): LotOwner
{
    return LotOwner::factory()->create($over + ['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2020-01-01']);
}

/** The agency of that name, made once and linked to an ownership elsewhere, so it is on the list. */
function otAgency(string $name): Contact
{
    $found = Contact::query()->where('organisation_name', $name)->first();
    if ($found !== null) {
        return $found;
    }
    $agency = Contact::factory()->organisation($name)->create(['first_name' => '', 'last_name' => '']);
    LotOwner::factory()->create(['agent_contact_id' => $agency->id]);

    return $agency;
}

/** A tenant stay in the test lot's household. */
function otStay(array $over = []): Occupancy
{
    return Occupancy::factory()->create($over + ['household_id' => test()->household->id, 'role' => 'tenant', 'moved_in' => '2025-01-01']);
}

function otStore(array $data): TestResponse
{
    return test()->post('/my-lots/'.test()->lot->id.'/tenants', $data + ['moved_in' => '2027-01-15', 'role' => 'tenant']);
}

/** @return list<string> */
function otKinds(): array
{
    return OwnerChange::query()->orderBy('id')->pluck('kind')->all();
}

it('moves a new tenant in through the wizard', function () {
    $this->actingAs($this->owner);
    $this->get("/my-lots/{$this->lot->id}/tenants/new")->assertOk()->assertSee('name="email"', false);

    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => '  Sam@Example.TEST '])->assertOk()
        ->assertSee('name="first_name"', false)->assertSee('sam@example.test')->assertDontSee('Already in BMS')
        ->assertSee('name="role"', false)->assertDontSee('name="phone"', false)
        ->assertSee('Managing agent for this household (optional)')->assertSee('name="household_agency"', false);

    otStore(['email' => '  Sam@Example.TEST ', 'first_name' => 'Sam', 'last_name' => 'Tenant', 'address_for_service' => 'PO Box 1', 'household_agency' => (string) otAgency('Bellingen Realty')->id])
        ->assertRedirect("/register/lots/{$this->lot->id}")->assertSessionHas('status');

    $sam = Contact::query()->where('email', 'sam@example.test')->sole();
    $stay = Occupancy::query()->where('contact_id', $sam->id)->sole();
    expect($sam->first_name)->toBe('Sam')->and($sam->address_for_service)->toBe('PO Box 1')->and($sam->hasLogin())->toBeFalse()
        ->and($stay->household_id)->toBe($this->household->id)->and($stay->role)->toBe('tenant')
        ->and($this->household->fresh()->agentOn('2027-01-15')->agency->organisation_name)->toBe('Bellingen Realty')->and($stay->moved_in->toDateString())->toBe('2027-01-15');
    $change = OwnerChange::query()->where('kind', 'moved_in')->sole();
    expect($change->occupancy_id)->toBe($stay->id)->and($change->contact_id)->toBe($sam->id)
        ->and($change->owner_contact_id)->toBe($this->owner->id)->and($change->lot_id)->toBe($this->lot->id)
        ->and(otKinds())->toBe(['moved_in', 'managing_agent']);
});

it('lets an owner choose any role but owner', function () {
    $this->actingAs($this->owner);

    $html = $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'new@example.test'])->assertOk()
        ->assertSee('name="role"', false)->getContent();

    preg_match('~<select[^>]*name="role".*?</select>~s', $html, $select);
    preg_match_all('~<option value="([^"]*)"[^>]*>([^<]*)</option>~', $select[0] ?? '', $options, PREG_SET_ORDER);
    $offered = collect($options)->mapWithKeys(fn (array $o) => [$o[1] => trim($o[2])])->all();

    expect($offered)->toBe([
        '' => 'Choose a role',
        'tenant' => 'Tenant',
        'family' => 'Family or partner',
        'visitor' => 'Visitor',
        'house_sitter' => 'House-sitter',
        'other' => 'Other',
    ])->and($html)->not->toContain('value="owner"');
});

it('says naturally how the person moved in, for each role', function (string $role, string $phrase) {
    $this->actingAs($this->owner);

    otStore(['email' => "{$role}@example.test", 'first_name' => 'Pat', 'last_name' => 'Person', 'role' => $role, 'expected_until' => '2027-03-01'])
        ->assertRedirect("/register/lots/{$this->lot->id}")
        ->assertSessionHas('status', "Pat Person now lives in 7a, as {$phrase}.");
})->with([
    'tenant' => ['tenant', 'a tenant'],
    'family' => ['family', 'family or partner'],
    'visitor' => ['visitor', 'a visitor'],
    'house-sitter' => ['house_sitter', 'a house-sitter'],
    'other' => ['other', 'other'],
]);

it('shows the role help on the wizard while Work hours is on', function () {
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'new@example.test'])->assertOk()
        ->assertSee('(i) Tenant: Rents a home here and lives here long term; this person is responsible for work hours.')
        ->assertSee('(i) Visitor: Stays here for a short time; this person is not responsible for work hours.')
        ->assertDontSee('(i) Owner:');
});

it('shows no role help on the wizard while Work hours is off', function () {
    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'new@example.test'])->assertOk()
        ->assertSee('name="role"', false)
        ->assertDontSee('responsible for work hours');
});

it('moves a family member in', function () {
    $this->actingAs($this->owner);

    otStore(['email' => 'fam@example.test', 'first_name' => 'Fay', 'last_name' => 'Family', 'role' => 'family'])
        ->assertRedirect("/register/lots/{$this->lot->id}")
        ->assertSessionHas('status', fn (string $m) => str_contains($m, 'as family or partner'));

    expect(Occupancy::query()->sole()->role)->toBe('family')->and(array_slice(otKinds(), -1))->toBe(['moved_in']);
});

it('refuses a posted owner role', function () {
    $this->actingAs($this->owner);

    otStore(['email' => 'boss@example.test', 'first_name' => 'Bo', 'last_name' => 'Ss', 'role' => 'owner'])
        ->assertOk()->assertSee('Choose how they live here.');

    expect(Occupancy::query()->exists())->toBeFalse();
});

it('needs an expected end for a visitor', function () {
    $this->actingAs($this->owner);
    $data = ['email' => 'vis@example.test', 'first_name' => 'Vi', 'last_name' => 'Sitor', 'role' => 'visitor'];

    otStore($data)->assertOk()->assertSee('A visitor or house-sitter needs an expected end date.');
    expect(Occupancy::query()->exists())->toBeFalse();

    otStore($data + ['expected_until' => '2027-02-01'])->assertRedirect("/register/lots/{$this->lot->id}");
    expect(Occupancy::query()->sole()->role)->toBe('visitor');
});

it('still refuses a known person with a home elsewhere, whatever the role', function () {
    $elsewhere = Household::factory()->create(['label' => 'Faraway 9']);
    $person = Contact::factory()->withoutLogin()->create(['email' => 'away@example.test']);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $elsewhere->id, 'role' => 'family', 'moved_in' => '2024-01-01']);
    $this->actingAs($this->owner);

    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'away@example.test'])->assertSee(OT_REFUSED, false);
    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => 'away@example.test', 'moved_in' => '2027-01-15', 'role' => 'visitor', 'expected_until' => '2027-02-01'])
        ->assertSee(OT_REFUSED, false);

    expect(otKinds())->toBe(['refused', 'refused']);
});

it('shows a known person read-only and moves them in', function () {
    $known = Contact::factory()->withoutLogin()->create(['first_name' => 'Kim', 'last_name' => 'Knownby', 'email' => 'kim@example.test', 'phone' => '0400 111 222', 'address_for_service' => '12 Quiet Rd']);
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'KIM@example.test'])->assertOk()
        ->assertSee('Kim Knownby')->assertSee('12 Quiet Rd')->assertSee('Already in BMS')
        ->assertDontSee('0400 111 222')->assertDontSee('name="first_name"', false);
    expect(OwnerChange::query()->sole()->only(['kind', 'contact_id']))->toBe(['kind' => 'looked_up', 'contact_id' => $known->id]);

    otStore(['email' => 'kim@example.test', 'first_name' => 'Changed', 'last_name' => 'Name', 'phone' => '999', 'address_for_service' => 'Elsewhere'])
        ->assertRedirect("/register/lots/{$this->lot->id}");

    $fresh = $known->fresh();
    expect($fresh->first_name)->toBe('Kim')->and($fresh->last_name)->toBe('Knownby')->and($fresh->phone)->toBe('0400 111 222')
        ->and($fresh->address_for_service)->toBe('12 Quiet Rd')
        ->and(Contact::query()->where('email', 'kim@example.test')->count())->toBe(1)
        ->and(Occupancy::query()->where('contact_id', $known->id)->sole()->role)->toBe('tenant')
        ->and(otKinds())->toBe(['looked_up', 'moved_in']);
});

it('refuses several matches, an organisation and a waiting removal', function () {
    Contact::factory()->withoutLogin()->create(['first_name' => 'Dana', 'email' => 'dup@example.test']);
    Contact::factory()->withoutLogin()->create(['first_name' => 'Dora', 'email' => 'dup@example.test']);
    Contact::factory()->organisation('Hidden Trust')->create(['email' => 'org@example.test']);
    $waiting = Contact::factory()->withoutLogin()->create(['first_name' => 'Wanda', 'email' => 'wait@example.test']);
    $removal = new RemovalRequest;
    $removal->forceFill(['contact_id' => $waiting->id, 'asked_at' => now(), 'asked_how' => 'on_page', 'asked_by' => $waiting->id, 'status' => RemovalRequest::WAITING])->save();
    $this->actingAs($this->owner);

    foreach (['dup@example.test', 'org@example.test', 'wait@example.test'] as $email) {
        $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => $email])
            ->assertOk()->assertSee(OT_REFUSED, false)
            ->assertDontSee('Dana')->assertDontSee('Dora')->assertDontSee('Hidden Trust')->assertDontSee('Wanda')->assertDontSee('name="moved_in"', false);
        // A forged step 2 gets the same answer, and nobody moves in.
        $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => $email, 'first_name' => 'New', 'last_name' => 'Person', 'moved_in' => '2027-01-15'])
            ->assertOk()->assertSee(OT_REFUSED, false);
    }

    expect(Occupancy::query()->where('household_id', $this->household->id)->exists())->toBeFalse()
        ->and(Contact::query()->where('first_name', 'New')->exists())->toBeFalse()
        ->and(OwnerChange::query()->where('kind', 'refused')->count())->toBe(6)
        ->and(OwnerChange::query()->whereNotNull('contact_id')->exists())->toBeFalse()
        ->and(otKinds())->each->toBe('refused');
});

it('refuses a person who lives in another household as a home', function () {
    $elsewhere = Household::factory()->create(['label' => 'Faraway 9']);
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Hana', 'last_name' => 'Homebody', 'email' => 'hana@example.test']);
    $home = Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $elsewhere->id, 'role' => 'family', 'moved_in' => '2024-01-01']);
    $this->actingAs($this->owner);

    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'hana@example.test'])
        ->assertOk()->assertSee(OT_REFUSED, false)->assertDontSee('Faraway 9')->assertDontSee('Homebody');
    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => 'hana@example.test', 'moved_in' => '2027-01-15'])
        ->assertOk()->assertSee(OT_REFUSED, false)->assertDontSee('Faraway 9')->assertDontSee('Homebody');

    expect($home->fresh()->moved_out)->toBeNull()
        ->and(Occupancy::query()->where('household_id', $this->household->id)->exists())->toBeFalse()
        ->and(OwnerChange::query()->whereNotNull('contact_id')->exists())->toBeFalse();
});

it('refuses a person who already lives in the household', function () {
    $person = Contact::factory()->withoutLogin()->create(['email' => 'here@example.test']);
    otStay(['contact_id' => $person->id, 'role' => 'visitor', 'expected_until' => '2027-03-01']);
    $this->actingAs($this->owner);

    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => 'here@example.test'])
        ->assertOk()->assertSee(OT_REFUSED, false);
    expect(Occupancy::query()->where('contact_id', $person->id)->count())->toBe(1);
});

it('refuses a current owner of the lot as their own tenant', function () {
    $coOwner = Contact::factory()->create(['email' => 'co@example.test']);
    otOwns($coOwner, $this->lot);
    $this->actingAs($this->owner);

    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'co@example.test'])
        ->assertOk()->assertSee(OT_REFUSED, false);
    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => 'co@example.test', 'moved_in' => '2027-01-15'])
        ->assertOk()->assertSee(OT_REFUSED, false);
    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => $this->owner->email, 'moved_in' => '2027-01-15'])
        ->assertOk()->assertSee(OT_REFUSED, false);

    expect(Occupancy::query()->where('household_id', $this->household->id)->exists())->toBeFalse();
});

it('lets a visitor elsewhere move in', function () {
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Vic', 'last_name' => 'Visiting', 'email' => 'vic@example.test', 'address_for_service' => null]);
    $visit = Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'visitor', 'moved_in' => '2027-01-01', 'expected_until' => '2027-02-01']);
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'vic@example.test'])->assertOk()
        ->assertSee('Vic Visiting')->assertSee('No address for service given');
    otStore(['email' => 'vic@example.test'])->assertRedirect("/register/lots/{$this->lot->id}");

    expect($visit->fresh()->moved_out)->toBeNull()
        ->and(Occupancy::query()->where('household_id', $this->household->id)->where('contact_id', $person->id)->exists())->toBeTrue();
});

it('ignores a forged contact id', function () {
    $someone = Contact::factory()->create();
    $this->actingAs($this->owner);

    otStore(['email' => 'fresh@example.test', 'first_name' => 'Fresh', 'last_name' => 'Face', 'contact_id' => $someone->id, 'phone' => '0400 000 000'])
        ->assertRedirect("/register/lots/{$this->lot->id}");

    $stay = Occupancy::query()->where('household_id', $this->household->id)->sole();
    expect($stay->contact_id)->not->toBe($someone->id)->and($stay->role)->toBe('tenant')
        ->and($stay->contact->email)->toBe('fresh@example.test')->and($stay->contact->phone)->toBeNull()
        ->and(Occupancy::query()->where('contact_id', $someone->id)->exists())->toBeFalse();
});

it('accepts a moving-in date back to the day the ownership began, and refuses one before it (#183)', function () {
    $this->actingAs($this->owner);

    otStore(['email' => 'early@example.test', 'first_name' => 'Early', 'last_name' => 'Entry', 'moved_in' => '2019-12-31'])
        ->assertOk()->assertSee('The moving-in date cannot be before you became owner of this lot (1 Jan 2020).');
    expect(Occupancy::query()->where('household_id', $this->household->id)->exists())->toBeFalse();

    otStore(['email' => 'late@example.test', 'first_name' => 'Late', 'last_name' => 'Entry', 'moved_in' => '2020-01-01'])
        ->assertRedirect("/register/lots/{$this->lot->id}");
    expect(Occupancy::query()->where('household_id', $this->household->id)->sole()->moved_in->toDateString())->toBe('2020-01-01');
});

it('checks the step-2 fields as the officers\' form does', function () {
    $this->actingAs($this->owner);

    otStore(['email' => 'x@example.test', 'first_name' => '', 'last_name' => 'Y', 'moved_in' => '2029-01-01', 'expected_until' => 'soon'])
        ->assertOk()->assertSee('The moving-in date can be at most a year from today (2028-01-20).')
        ->assertSee('Give the date as year-month-day.')->assertSee('name="first_name"', false)->assertSee('x@example.test');
    expect(Contact::query()->where('email', 'x@example.test')->exists())->toBeFalse();
});

it('shows the setting message once on step 2', function () {
    DB::table('policy_version_settings')->where('setting_key', 'wh.roles_owing')->delete();
    $this->actingAs($this->owner);

    $r = otStore(['email' => 'late@example.test', 'first_name' => 'Late', 'last_name' => 'Comer', 'moved_in' => '2027-01-15']);
    $html = $r->assertOk()->assertSee('name="first_name"', false)->getContent();
    expect(Occupancy::query()->count())->toBe(0);
    $message = e(app(Moves::class)->settingErrorFor('2027-01-15'));
    expect($message)->not->toBe('')->and(substr_count($html, $message))->toBe(1);
});

it('refuses, as any other step-2 refusal, when the person vanishes before the store', function () {
    $kim = Contact::factory()->withoutLogin()->create(['first_name' => 'Kim', 'last_name' => 'Gone', 'email' => 'gone@example.test']);
    $this->actingAs($this->owner);
    // When the store locks the email rows, the contact's email is cleared, as an officer's edit could.
    DB::listen(function ($query) use ($kim) {
        if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'contacts')) {
            DB::table('contacts')->where('id', $kim->id)->update(['email' => null]);
        }
    });

    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => 'gone@example.test', 'moved_in' => '2027-01-15', 'role' => 'tenant'])
        ->assertOk()->assertSee(OT_REFUSED, false);
    expect(otKinds())->toBe(['refused'])->and(Occupancy::query()->count())->toBe(0);
});

it('counts a step 2 that is not saved as a look-up, and refuses before showing a name', function () {
    Contact::factory()->withoutLogin()->create(['first_name' => 'Kai', 'last_name' => 'Known', 'email' => 'kai@example.test']);
    $homed = Contact::factory()->withoutLogin()->create(['first_name' => 'Hal', 'last_name' => 'Homed', 'email' => 'hal@example.test']);
    Occupancy::factory()->create(['contact_id' => $homed->id, 'role' => 'tenant', 'moved_in' => '2024-01-01']);
    $this->actingAs($this->owner);

    otStore(['email' => 'kai@example.test', 'moved_in' => 'soon'])->assertOk()->assertSee('Kai Known');
    expect(otKinds())->toBe(['looked_up']);

    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => 'hal@example.test', 'moved_in' => 'soon'])
        ->assertOk()->assertSee(OT_REFUSED, false)->assertDontSee('Hal Homed');
    expect(otKinds())->toBe(['looked_up', 'refused']);

    // A step 2 for an unknown email that cannot be saved counts as well; past the day's limit, nothing is shown.
    foreach (range(1, 7) as $n) {
        $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => "n{$n}@example.test"])->assertOk();
    }
    otStore(['email' => 'nobody@example.test', 'moved_in' => 'soon'])->assertOk()->assertSee('name="first_name"', false);
    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants", ['email' => 'kai@example.test', 'moved_in' => 'soon'])
        ->assertOk()->assertSee(OT_TOO_MANY)->assertDontSee('Kai Known');
});

it('asks for the household when the lot has several, and only its own', function () {
    $second = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7b']);
    $foreign = Household::factory()->create();
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'two@example.test'])->assertOk()->assertSee('name="household_id"', false);
    otStore(['email' => 'two@example.test', 'first_name' => 'Two', 'last_name' => 'Homes'])->assertOk()->assertSee('Choose the household.');
    otStore(['email' => 'two@example.test', 'first_name' => 'Two', 'last_name' => 'Homes', 'household_id' => $foreign->id])->assertOk()->assertSee('Choose the household.');
    expect(Occupancy::query()->exists())->toBeFalse();

    otStore(['email' => 'two@example.test', 'first_name' => 'Two', 'last_name' => 'Homes', 'household_id' => $second->id])->assertRedirect();
    expect(Occupancy::query()->sole()->household_id)->toBe($second->id);
});

it('stops the eleventh look-up of the day', function () {
    $this->actingAs($this->owner);

    foreach (range(1, 10) as $n) {
        $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => "n{$n}@example.test"])->assertOk()->assertSee('name="first_name"', false);
    }
    $this->followingRedirects()->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'n11@example.test'])
        ->assertOk()->assertSee(OT_TOO_MANY)->assertDontSee('name="first_name"', false);

    // The next day starts afresh, with a new log-in: a session ends after session_absolute_hours (#154).
    $this->travel(1)->days();
    $this->actingAs($this->owner);
    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'n12@example.test'])->assertOk()->assertSee('name="first_name"', false);
});

it('moves a tenant out and withdraws a stay', function () {
    $leaving = otStay();
    $staying = otStay();
    $old = otStay(['moved_in' => '2021-01-01', 'moved_out' => '2022-01-01']);
    $this->actingAs($this->owner);

    $this->get("/my-lots/{$this->lot->id}/stays/{$leaving->id}/move-out")->assertOk()->assertSee('name="moved_out"', false);
    $this->post("/my-lots/{$this->lot->id}/stays/{$leaving->id}/move-out", ['moved_out' => '2027-01-18', 'notes' => 'Keys returned'])
        ->assertRedirect("/register/lots/{$this->lot->id}")->assertSessionHas('status');
    expect($leaving->fresh()->moved_out->toDateString())->toBe('2027-01-18')
        ->and(FinalAccount::query()->where('occupancy_id', $leaving->id)->exists())->toBeTrue();

    $this->post("/my-lots/{$this->lot->id}/stays/{$staying->id}/withdraw", ['reason' => '  '])->assertSessionHasErrors('reason');
    $this->post("/my-lots/{$this->lot->id}/stays/{$staying->id}/withdraw", ['reason' => 'Never lived here'])
        ->assertRedirect("/register/lots/{$this->lot->id}");
    expect($staying->fresh()->withdrawn_at)->not->toBeNull();

    // An ended stay is left to the officers (#183).
    $this->post("/my-lots/{$this->lot->id}/stays/{$old->id}/withdraw", ['reason' => 'Never lived here'])->assertForbidden();
    expect($old->fresh()->withdrawn_at)->toBeNull();

    expect(OwnerChange::query()->orderBy('id')->get()->map->only(['kind', 'occupancy_id', 'contact_id'])->all())->toBe([
        ['kind' => 'moved_out', 'occupancy_id' => $leaving->id, 'contact_id' => $leaving->contact_id],
        ['kind' => 'withdrew', 'occupancy_id' => $staying->id, 'contact_id' => $staying->contact_id],
    ]);
});

it('refuses a move-out dated after today or before the moving-in date', function () {
    $stay = otStay();
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/move-out", ['moved_out' => '2027-01-21'])->assertSessionHasErrors('moved_out');
    $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/move-out", ['moved_out' => '2024-12-31'])->assertSessionHasErrors('moved_out');
    expect($stay->fresh()->moved_out)->toBeNull()->and(OwnerChange::query()->exists())->toBeFalse();
});

it('offers no move-out before the moving-in date', function () {
    $future = otStay(['moved_in' => '2027-02-01']);
    $this->actingAs($this->owner);

    $this->get("/my-lots/{$this->lot->id}/stays/{$future->id}/move-out")->assertNotFound();
    $this->post("/my-lots/{$this->lot->id}/stays/{$future->id}/move-out", ['moved_out' => '2027-01-20'])->assertNotFound();
});

it('refuses to withdraw a stay from before the ownership', function () {
    $newOwner = Contact::factory()->inGroup('residents')->create();
    otOwns($newOwner, $this->lot, ['owned_from' => '2023-01-01']);
    $before = otStay(['moved_in' => '2020-01-01', 'moved_out' => '2021-01-01']);
    $this->actingAs($newOwner);

    $this->post("/my-lots/{$this->lot->id}/stays/{$before->id}/withdraw", ['reason' => 'Rewriting history'])->assertForbidden();
    expect($before->fresh()->withdrawn_at)->toBeNull()->and(OwnerChange::query()->exists())->toBeFalse();
});

it('withdraws the stay that holds the bills tick as an officer would', function () {
    $setUp = function (Household $household) {
        $payer = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2024-01-01']);
        $other = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'family', 'moved_in' => '2025-01-01']);
        $ended = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2022-01-01', 'moved_out' => '2023-01-01']);
        $final = new FinalAccount;
        $final->forceFill(['occupancy_id' => $ended->id, 'raised_on' => '2023-01-01'])->save();

        return [$payer, $other, $ended, $final];
    };
    $result = fn (array $rows) => [
        $rows[0]->fresh()->receives_bills, $rows[0]->fresh()->withdrawn_at !== null,
        $rows[1]->fresh()->receives_bills, $rows[2]->fresh()->withdrawn_at !== null, $rows[3]->fresh()->withdrawn_at !== null,
    ];

    $mine = $setUp($this->household);
    expect($mine[0]->fresh()->receives_bills)->toBeTrue();
    $officerLot = Household::factory()->create();
    $theirs = $setUp($officerLot);

    $this->actingAs($this->owner);
    $this->post("/my-lots/{$this->lot->id}/stays/{$mine[0]->id}/withdraw", ['reason' => 'Wrong person'])->assertRedirect();
    // An ended stay with its final account is the officers' to withdraw (#183).
    $this->post("/my-lots/{$this->lot->id}/stays/{$mine[2]->id}/withdraw", ['reason' => 'Wrong person'])->assertForbidden();
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $this->post("/register/occupancies/{$theirs[0]->id}/withdraw", ['reason' => 'Wrong person'])->assertRedirect();
    $this->post("/register/occupancies/{$mine[2]->id}/withdraw", ['reason' => 'Wrong person'])->assertRedirect();
    $this->post("/register/occupancies/{$theirs[2]->id}/withdraw", ['reason' => 'Wrong person'])->assertRedirect();

    expect($result($mine))->toBe($result($theirs))->toBe([false, true, true, true, true]);
});

it('leaves to the officers a stay that began before the ownership, ended, or has a final account (#183)', function () {
    $newOwner = Contact::factory()->inGroup('residents')->create();
    otOwns($newOwner, $this->lot, ['owned_from' => '2023-01-01']);
    $inherited = otStay(['moved_in' => '2022-06-01']);
    $ended = otStay(['moved_in' => '2024-01-01', 'moved_out' => '2025-01-01']);
    $endsLater = otStay(['moved_in' => '2024-01-01', 'moved_out' => '2027-03-01']);
    $final = new FinalAccount;
    $final->forceFill(['occupancy_id' => $endsLater->id, 'raised_on' => '2027-01-10'])->save();
    $mine = otStay(['moved_in' => '2024-01-01']);
    $this->actingAs($newOwner);

    foreach ([$inherited, $ended, $endsLater] as $stay) {
        $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/withdraw", ['reason' => 'Rewriting history'])->assertForbidden();
        expect($stay->fresh()->withdrawn_at)->toBeNull();
    }
    expect($final->fresh()->withdrawn_at)->toBeNull();

    $page = $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk();
    foreach ([$inherited, $ended, $endsLater] as $stay) {
        $page->assertDontSee("/my-lots/{$this->lot->id}/stays/{$stay->id}/withdraw", false);
    }
    $page->assertSee("/my-lots/{$this->lot->id}/stays/{$mine->id}/withdraw", false);

    $this->post("/my-lots/{$this->lot->id}/stays/{$mine->id}/withdraw", ['reason' => 'Wrong person'])->assertRedirect();
    expect($mine->fresh()->withdrawn_at)->not->toBeNull();
});

it('refuses another lot\'s stay and one in a withdrawn household', function () {
    $foreign = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2025-01-01']);
    $orphan = Occupancy::factory()->create(['role' => 'tenant', 'moved_in' => '2025-01-01', 'household_id' => Household::factory()->create(['withdrawn_at' => now()])->id]);
    $this->actingAs($this->owner);

    foreach ([$foreign, $orphan] as $stay) {
        $this->get("/my-lots/{$this->lot->id}/stays/{$stay->id}/move-out")->assertNotFound();
        $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/move-out", ['moved_out' => '2027-01-18'])->assertNotFound();
        $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/withdraw", ['reason' => 'X'])->assertNotFound();
        $fresh = $stay->fresh();
        expect($fresh->moved_out)->toBeNull()->and($fresh->withdrawn_at)->toBeNull();
    }
    expect(OwnerChange::query()->exists())->toBeFalse();
});

it('moves a family member out', function () {
    $family = otStay(['role' => 'family']);
    $this->actingAs($this->owner);

    $this->get("/my-lots/{$this->lot->id}/stays/{$family->id}/move-out")->assertOk();
    $this->post("/my-lots/{$this->lot->id}/stays/{$family->id}/move-out", ['moved_out' => '2027-01-19'])
        ->assertRedirect("/register/lots/{$this->lot->id}");
    expect($family->fresh()->moved_out->toDateString())->toBe('2027-01-19')->and(array_slice(otKinds(), -1))->toBe(['moved_out']);
});

it('lets an owner move themselves out', function () {
    $mine = otStay(['contact_id' => $this->owner->id, 'role' => 'owner', 'receives_bills' => true]);
    $family = otStay(['role' => 'family', 'receives_bills' => false]);
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/stays/{$mine->id}/move-out", ['moved_out' => '2027-01-19'])
        ->assertRedirect("/register/lots/{$this->lot->id}");
    expect($mine->fresh()->moved_out->toDateString())->toBe('2027-01-19')->and($family->fresh()->receives_bills)->toBeTrue();
});

it('refuses a co-owner\'s stay, whatever its role', function () {
    $other = Contact::factory()->inGroup('residents')->create();
    otOwns($other, $this->lot);
    $theirs = otStay(['contact_id' => $other->id, 'role' => 'family']);
    $this->actingAs($this->owner);
    $lots = "/my-lots/{$this->lot->id}";

    $this->get("{$lots}/stays/{$theirs->id}/move-out")->assertNotFound();
    $this->post("{$lots}/stays/{$theirs->id}/move-out", ['moved_out' => '2027-01-18'])->assertNotFound();
    $this->post("{$lots}/stays/{$theirs->id}/withdraw", ['reason' => 'X'])->assertNotFound();
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertDontSee("{$lots}/stays/{$theirs->id}/", false);
    expect($theirs->fresh()->moved_out)->toBeNull()->and(OwnerChange::query()->exists())->toBeFalse();
});

it('treats a former owner as anyone else', function () {
    $other = Contact::factory()->inGroup('residents')->create();
    otOwns($other, $this->lot, ['owned_to' => '2026-06-01']);
    $theirs = otStay(['contact_id' => $other->id, 'role' => 'owner']);
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/stays/{$theirs->id}/move-out", ['moved_out' => '2027-01-18'])->assertRedirect();
    expect($theirs->fresh()->moved_out)->not->toBeNull();
});

it('withdraws a family stay that overlaps the ownership', function () {
    $family = otStay(['role' => 'family']);
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/stays/{$family->id}/withdraw", ['reason' => 'Wrong person'])->assertRedirect();
    expect($family->fresh()->withdrawn_at)->not->toBeNull();
});

it('refuses a former owner, a leaving user and a non-owner', function () {
    $former = Contact::factory()->inGroup('residents')->create();
    otOwns($former, $this->lot, ['owned_to' => '2027-01-20']);
    $leaving = Contact::factory()->leavingUser()->create();
    otOwns($leaving, $this->lot);
    $withdrawn = Contact::factory()->inGroup('residents')->create();
    otOwns($withdrawn, $this->lot)->withdraw('Entered by mistake');
    $stranger = Contact::factory()->inGroup('residents')->create();
    otOwns($stranger, Lot::factory()->create());
    $stay = otStay();

    foreach ([$former, $leaving, $withdrawn, $stranger] as $who) {
        $this->actingAs($who);
        $this->get("/my-lots/{$this->lot->id}/tenants/new")->assertForbidden();
        $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'a@example.test'])->assertForbidden();
        otStore(['email' => 'a@example.test', 'first_name' => 'A', 'last_name' => 'B'])->assertForbidden();
        $this->get("/my-lots/{$this->lot->id}/stays/{$stay->id}/move-out")->assertForbidden();
        $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/move-out", ['moved_out' => '2027-01-18'])->assertForbidden();
        $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    }
    expect(OwnerChange::query()->exists())->toBeFalse()
        ->and(Contact::query()->where('email', 'a@example.test')->exists())->toBeFalse()
        ->and($stay->fresh()->moved_out)->toBeNull();
});

it('offers no move-in to a lot without a household', function () {
    $empty = Lot::factory()->create();
    otOwns($this->owner, $empty);
    $this->actingAs($this->owner);

    $this->get("/my-lots/{$empty->id}/tenants/new")->assertNotFound();
    $this->post("/my-lots/{$empty->id}/tenants/lookup", ['email' => 'a@example.test'])->assertNotFound();
    // My details shows both of the owner's lots; only the one with a household offers it.
    $this->followingRedirects()->get("/register/lots/{$empty->id}")->assertOk()
        ->assertSee('id="lot-'.$empty->id.'"', false)->assertDontSee("/my-lots/{$empty->id}/tenants/new", false)
        ->assertSee("/my-lots/{$this->lot->id}/tenants/new", false);
});

it('shows the owner controls on the lot page and hides them from a tenant', function () {
    $tenant = Contact::factory()->inGroup('residents')->create();
    $current = otStay(['contact_id' => $tenant->id]);
    $agent = app(Moves::class)->recordHouseholdAgent($this->household, otAgency('Bellingen Realty'), '2025-01-01');
    $future = otStay(['moved_in' => '2027-03-01']);
    $family = otStay(['role' => 'family']);
    $lots = "/my-lots/{$this->lot->id}";

    $this->actingAs($this->owner)->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertSee('Someone is moving in')->assertSee("{$lots}/tenants/new", false)
        ->assertSee('Bellingen Realty')
        ->assertSee("{$lots}/stays/{$current->id}/move-out", false)
        ->assertSee("{$lots}/households/{$this->household->id}/managing-agent", false)
        ->assertSee("{$lots}/household-agents/{$agent->id}/withdraw", false)
        ->assertDontSee("{$lots}/stays/{$current->id}/managing-agent", false)
        ->assertSee("{$lots}/stays/{$current->id}/withdraw", false)
        ->assertDontSee("{$lots}/stays/{$future->id}/move-out", false)
        ->assertSee("{$lots}/stays/{$future->id}/withdraw", false)
        ->assertSee("{$lots}/stays/{$family->id}/move-out", false)
        ->assertSee("{$lots}/stays/{$family->id}/withdraw", false)
        ->assertDontSee('/register/occupancies/', false);

    $this->actingAs($tenant)->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertDontSee('/my-lots/', false)->assertDontSee('Someone is moving in')->assertDontSee('Bellingen Realty');

    // Someone who edits the register and owns the lot sees the officers' controls only.
    $officer = Contact::factory()->inGroup('admin-team', 'residents')->create();
    otOwns($officer, $this->lot);
    $this->actingAs($officer)->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertDontSee('/my-lots/', false)->assertSee("/register/households/{$this->household->id}/managing-agent", false);
});

it('records the household agent and the owner change on a wizard move-in, and offers no field when one is in force', function () {
    $this->actingAs($this->owner);
    $agency = otAgency('Bellingen Realty');
    otStore(['email' => 'sam@example.test', 'first_name' => 'Sam', 'last_name' => 'Tenant', 'household_agency' => (string) $agency->id])->assertRedirect();
    expect(otKinds())->toBe(['moved_in', 'managing_agent'])
        ->and($this->household->fresh()->agentOn('2027-01-20')->agency->organisation_name)->toBe('Bellingen Realty');
    $change = OwnerChange::query()->where('kind', 'managing_agent')->sole();
    expect($change->lot_id)->toBe($this->lot->id)->and($change->owner_contact_id)->toBe($this->owner->id)
        ->and($change->contact_id)->toBe($agency->id)->and($change->household_id)->toBe($this->household->id)
        ->and($change->occupancy_id)->toBeNull();

    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'kim@example.test'])->assertOk()
        ->assertDontSee('name="household_agency"', false);

    // A stale form: the household has an agent now, so the move-in is refused and nothing is saved.
    otStore(['email' => 'kim@example.test', 'first_name' => 'Kim', 'last_name' => 'Tenant', 'household_agency' => (string) otAgency('Other Realty')->id])
        ->assertOk()->assertSee('This household already has a managing agent. Change it on the lot page.');
    expect(Contact::query()->where('email', 'kim@example.test')->exists())->toBeFalse()
        ->and(otKinds())->toBe(['moved_in', 'managing_agent']);
});

it('withdraws the household agent record for an owner, with a reason, and records the change', function () {
    $early = app(Moves::class)->recordHouseholdAgent($this->household, otAgency('Early Realty'), '2026-01-01');
    $late = app(Moves::class)->recordHouseholdAgent($this->household, otAgency('Late Realty'), '2026-06-01');
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/household-agents/{$late->id}/withdraw", ['reason' => ' '])->assertSessionHasErrors('reason');
    expect($late->fresh()->withdrawn_at)->toBeNull();

    $this->post("/my-lots/{$this->lot->id}/household-agents/{$late->id}/withdraw", ['reason' => 'Typed on the wrong household'])
        ->assertRedirect("/register/lots/{$this->lot->id}#household-{$this->household->id}");
    expect($late->fresh()->withdrawn_at)->not->toBeNull()->and($early->fresh()->withdrawn_at)->toBeNull();
    $change = OwnerChange::query()->sole();
    expect($change->kind)->toBe('withdrew')->and($change->household_id)->toBe($this->household->id)->and($change->occupancy_id)->toBeNull();

    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertSeeTextInOrder(['Managing agent', 'Early Realty', 'since']);
});

it('refuses an owner withdrawing a household agent record from before their ownership (#183)', function () {
    $newOwner = Contact::factory()->inGroup('residents')->create();
    otOwns($newOwner, $this->lot, ['owned_from' => '2026-03-01']);
    $before = app(Moves::class)->recordHouseholdAgent($this->household, otAgency('Early Realty'), '2026-01-01');
    $during = app(Moves::class)->recordHouseholdAgent($this->household, otAgency('Late Realty'), '2026-06-01');
    $this->actingAs($newOwner);

    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertSee("/my-lots/{$this->lot->id}/household-agents/{$during->id}/withdraw", false);
    $this->post("/my-lots/{$this->lot->id}/household-agents/{$before->id}/withdraw", ['reason' => 'X'])->assertForbidden();
    expect($before->fresh()->withdrawn_at)->toBeNull()->and(OwnerChange::query()->exists())->toBeFalse();

    $this->post("/my-lots/{$this->lot->id}/household-agents/{$during->id}/withdraw", ['reason' => 'Wrong agency'])->assertRedirect();
    expect($during->fresh()->withdrawn_at)->not->toBeNull();

    // With the later record gone, the earlier one is in force today, but still not this owner's to withdraw.
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()
        ->assertDontSee("/my-lots/{$this->lot->id}/household-agents/{$before->id}/withdraw", false);
});

it('refuses an owner withdrawing a household agent record of another lot', function () {
    $foreign = app(Moves::class)->recordHouseholdAgent(Household::factory()->create(), otAgency('Elsewhere Realty'), '2026-01-01');
    $this->actingAs($this->owner);

    $this->post("/my-lots/{$this->lot->id}/household-agents/{$foreign->id}/withdraw", ['reason' => 'X'])->assertNotFound();
    expect($foreign->fresh()->withdrawn_at)->toBeNull()->and(OwnerChange::query()->exists())->toBeFalse();
});

it('shows the field when the latest record is a "none", and refuses a same-date "none" on the form without a refused change', function () {
    app(Moves::class)->recordHouseholdAgent($this->household, otAgency('Old Realty'), '2020-01-01');
    app(Moves::class)->recordHouseholdAgent($this->household, null, '2021-01-01');
    $this->actingAs($this->owner);
    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'sam@example.test'])->assertOk()->assertSee('name="household_agency"', false);

    app(Moves::class)->recordHouseholdAgent($this->household, null, '2027-01-15');
    otStore(['email' => 'sam@example.test', 'first_name' => 'Sam', 'last_name' => 'Tenant', 'household_agency' => (string) otAgency('New Realty')->id])
        ->assertOk()->assertSee('This household already has a managing agent. Change it on the lot page.');
    expect(otKinds())->not->toContain('refused')->and(Contact::query()->where('email', 'sam@example.test')->exists())->toBeFalse();
});

it('refuses an owner a move-out dated before they became owner, and leaves earlier ones to the officers (#183)', function () {
    $newOwner = Contact::factory()->inGroup('residents')->create();
    otOwns($newOwner, $this->lot, ['owned_from' => '2026-06-01']);
    $tenant = otStay(['contact_id' => Contact::factory()->create()->id, 'moved_in' => '2020-03-01']);
    $this->actingAs($newOwner);

    $this->post("/my-lots/{$this->lot->id}/stays/{$tenant->id}/move-out", ['moved_out' => '2021-01-01'])
        ->assertSessionHasErrors(['moved_out' => 'The moving-out date cannot be before you became owner of this lot (1 Jun 2026). Ask whoever keeps the register to record an earlier move.']);
    expect($tenant->fresh()->moved_out)->toBeNull()->and(FinalAccount::count())->toBe(0);

    $this->post("/my-lots/{$this->lot->id}/stays/{$tenant->id}/move-out", ['moved_out' => '2026-06-01'])->assertSessionHasNoErrors();
    expect($tenant->fresh()->moved_out->toDateString())->toBe('2026-06-01');
});

it('refuses an owner a managing agent record from before they became owner (#183)', function () {
    $newOwner = Contact::factory()->inGroup('residents')->create();
    otOwns($newOwner, $this->lot, ['owned_from' => '2026-06-01']);
    $this->actingAs($newOwner);
    $url = "/my-lots/{$this->lot->id}/households/{$this->household->id}/managing-agent";

    $this->post($url, ['agency' => (string) otAgency('Bellingen Realty')->id, 'applies_from' => '2025-01-01'])
        ->assertSessionHasErrors(['applies_from' => 'The date cannot be before you became owner of this lot (1 Jun 2026). Ask whoever keeps the register to record an earlier one.']);
    expect($this->household->agents()->count())->toBe(0);

    $this->post($url, ['agency' => (string) otAgency('Bellingen Realty')->id, 'applies_from' => '2026-06-01'])->assertSessionHasNoErrors();
    expect($this->household->agents()->count())->toBe(1);
});

it('counts a move-in posted without its look-up, so step 2 cannot try emails past the limit (#440)', function () {
    config(['register.owner_lookups_per_day' => 1]);
    Contact::factory()->create(['email' => 'away@example.test', 'first_name' => 'Real', 'last_name' => 'Name']);
    $this->actingAs($this->owner);

    // The look-up counts; the move-in that follows it does not count again.
    $this->post("/my-lots/{$this->lot->id}/tenants/lookup", ['email' => 'sam@example.test'])->assertOk();
    otStore(['email' => 'sam@example.test', 'first_name' => 'Sam', 'last_name' => 'Tenant'])->assertSessionHas('status');

    // Another email, posted directly, is refused before it can show whose it is.
    otStore(['email' => 'away@example.test', 'first_name' => 'X', 'last_name' => 'Y'])->assertSessionHasErrors(['email' => OT_TOO_MANY]);
    expect(Occupancy::query()->count())->toBe(1);
});
