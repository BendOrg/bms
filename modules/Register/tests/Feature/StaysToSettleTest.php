<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\Register\Mail\StayPastEnd;
use Modules\Register\Mail\StayRecorded;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Tests\Support\PolicyFixture;

/* The lot's owner confirms a stay someone recorded there, and is asked once when one runs past its end (#452). */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    Mail::fake();
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '',
        'core.leaving_grace_days' => '7', 'register.stay_max_months' => '6', 'register.declared_stays_count' => 'once_confirmed'], '2026-01-01');
    $this->lot = Lot::factory()->create(['lot_no' => '7']);
    $this->household = Household::factory()->create(['lot_id' => $this->lot->id, 'label' => '7a']);
    $this->owner = stsPerson('Olive', 'Owner');
    stsOwns($this->owner, $this->lot);
    $this->guest = stsPerson('Vera', 'Visitor');
});

function stsPerson(string $first, string $last, string $group = 'residents'): Contact
{
    return Contact::factory()->inGroup($group)->create(['first_name' => $first, 'last_name' => $last, 'details_confirmed_at' => now()]);
}

function stsOwns(Contact $owner, Lot $lot): void
{
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2020-01-01']);
}

/** Vera records a stay at Lot 7 through the page. */
function stsRecord(): Occupancy
{
    test()->actingAs(test()->guest)->post('/me/stays', ['household_id' => test()->household->id, 'role' => 'visitor', 'expected_until' => '2027-03-01'])
        ->assertRedirect('/me')->assertSessionHasNoErrors();

    return Occupancy::query()->where('contact_id', test()->guest->id)->sole();
}

function stsStay(string $until, array $more = []): Occupancy
{
    return Occupancy::factory()->create(['contact_id' => test()->guest->id, 'household_id' => test()->household->id, 'role' => 'house_sitter',
        'moved_in' => '2026-12-01', 'expected_until' => $until] + $more);
}

it('asks the owner by email and on the home page, and the owner confirms the stay for the officers too', function () {
    $stay = stsRecord();
    Mail::assertQueued(StayRecorded::class, 1);
    Mail::assertQueued(StayRecorded::class, fn (StayRecorded $mail) => $mail->hasTo($this->owner->email));

    $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('Vera Visitor recorded a stay at your Lot 7. Is it right?');
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()->assertSee('Confirm the stay')->assertSee('to confirm');
    $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/confirm")
        ->assertRedirect("/register/lots/{$this->lot->id}")->assertSessionHas('status', 'The stay of Vera Visitor is confirmed.');

    expect($stay->fresh()->self_declared)->toBeFalse()
        ->and(OwnerChange::query()->unchecked()->count())->toBe(0)
        ->and(OwnerChange::query()->where('kind', 'declared_stay')->sole()->checked_by)->toBe($this->owner->id);
    $this->get('/')->assertDontSee('Is it right?');
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertDontSee('Confirm the stay');
    $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/confirm")->assertNotFound();
});

it('lets the owner withdraw a stay that is wrong', function () {
    $stay = stsRecord();

    $this->actingAs($this->owner)->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/withdraw", ['reason' => 'Made-up: never stayed here'])->assertSessionHasNoErrors();

    expect($stay->fresh()->withdrawn_at)->not->toBeNull();
    $this->get('/')->assertDontSee('Is it right?');
});

it('lets nobody but an owner of that lot confirm, and never their own stay', function () {
    $stay = stsRecord();
    $url = "/my-lots/{$this->lot->id}/stays/{$stay->id}/confirm";
    $elsewhere = stsPerson('Nora', 'Neighbour');
    $other = Lot::factory()->create(['lot_no' => '8']);
    stsOwns($elsewhere, $other);

    $this->actingAs($this->guest)->post($url)->assertForbidden();
    $this->actingAs($elsewhere)->post($url)->assertForbidden();
    $this->post("/my-lots/{$other->id}/stays/{$stay->id}/confirm")->assertNotFound();
    $this->get('/')->assertDontSee('Is it right?');

    // Someone staying on a lot they own as well: another person confirms it.
    stsOwns($this->guest, $this->lot);
    $this->actingAs($this->guest)->post($url)->assertForbidden();
    expect($stay->fresh()->self_declared)->toBeTrue();
});

it('still lets an officer confirm, and says that the owner was asked', function () {
    $stay = stsRecord();
    $officer = stsPerson('Cass', 'Checker', 'admin-team');

    // The lot's page says that the stay waits, and where an officer settles it (#484).
    $this->actingAs($officer)->get("/register/lots/{$this->lot->id}")->assertOk()->assertSee('to confirm')
        ->assertSee('Confirm it under <a href="/owner-changes">', false)->assertDontSee('Confirm the stay');
    $this->actingAs($officer)->get('/owner-changes')->assertOk()->assertSee('Confirm the stay')->assertSee('The owner has been asked');
    $this->post('/owner-changes/'.OwnerChange::query()->sole()->id.'/checked')->assertRedirect('/owner-changes');

    expect($stay->fresh()->self_declared)->toBeFalse();
    $this->get("/register/lots/{$this->lot->id}")->assertOk()->assertDontSee('to confirm');
    $this->actingAs($this->owner)->get('/')->assertDontSee('Is it right?');
});

it('asks the officers alone when no owner can log in', function () {
    $this->owner->forceFill(['active' => false])->save();
    stsRecord();
    Mail::assertNothingQueued();

    $this->actingAs(stsPerson('Cass', 'Checker', 'admin-team'))->get('/owner-changes')->assertOk()
        ->assertSee('Confirm the stay')->assertDontSee('The owner has been asked');
});

it('reminds the owner once after the expected end, and again only when a longer stay runs out too', function () {
    $stay = stsStay('2027-01-20');
    $this->artisan('register:remind-stays')->assertExitCode(0);
    Mail::assertNothingQueued();

    $this->travelTo(CarbonImmutable::parse('2027-01-21 01:20', 'Australia/Sydney'));
    $this->artisan('register:remind-stays')->assertExitCode(0);
    $this->artisan('register:remind-stays')->assertExitCode(0);
    Mail::assertQueued(StayPastEnd::class, 1);
    Mail::assertQueued(StayPastEnd::class, fn (StayPastEnd $mail) => $mail->hasTo($this->owner->email));
    $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('Has Vera Visitor left your Lot 7?');
    $this->followingRedirects()->get("/register/lots/{$this->lot->id}")->assertOk()->assertSee('was to end');

    $this->post("/my-lots/{$this->lot->id}/stays/{$stay->id}/expected-until", ['expected_until' => '2027-02-10'])->assertSessionHasNoErrors();
    $this->get('/')->assertDontSee('Has Vera Visitor left');
    $this->travelTo(CarbonImmutable::parse('2027-02-11 01:20', 'Australia/Sydney'));
    $this->artisan('register:remind-stays')->assertExitCode(0);
    Mail::assertQueued(StayPastEnd::class, 2);
});

it('mails nobody about an ended, a withdrawn or a long past stay', function () {
    stsStay('2027-01-10', ['moved_out' => '2027-01-09']);
    stsStay('2026-12-20');
    stsStay('2027-01-10')->withdraw('Made-up reason', $this->owner);

    $this->artisan('register:remind-stays')->assertExitCode(0);

    Mail::assertNothingQueued();
});

it('shows the officers the stays past their end that no owner can settle, and only those', function () {
    stsStay('2027-01-10');
    $empty = Lot::factory()->create(['lot_no' => '9']);
    $organisation = Contact::factory()->withoutLogin()->create();
    stsOwns($organisation, $empty);
    $sitter = stsPerson('Sam', 'Sitter');
    Occupancy::factory()->create(['contact_id' => $sitter->id, 'household_id' => Household::factory()->create(['lot_id' => $empty->id])->id,
        'role' => 'house_sitter', 'moved_in' => '2026-12-01', 'expected_until' => '2027-01-10']);
    $officer = stsPerson('Cass', 'Checker', 'admin-team');

    $this->artisan('register:remind-stays')->assertExitCode(0);
    Mail::assertQueued(StayPastEnd::class, 1);
    $this->actingAs($officer)->get('/')->assertOk()->assertSee('Stays past their expected end');
    $this->get('/owner-changes')->assertOk()->assertSee('Stays past their expected end')->assertSee('Sam Sitter')->assertDontSee('Vera Visitor');
    $this->actingAs(stsPerson('Rae', 'Resident'))->get('/')->assertDontSee('Stays past their expected end');
});

it('writes both emails for people', function () {
    $stay = stsStay('2027-01-10');

    (new StayRecorded($stay))->to($this->owner)->assertHasSubject('Please confirm a stay at Lot 7')
        ->assertSeeInHtml('Vera Visitor has recorded a stay at Lot 7, as house-sitter, until about')
        ->assertSeeInHtml("/register/lots/{$this->lot->id}#stay-{$stay->id}");
    (new StayPastEnd($stay))->to($this->owner)->assertHasSubject('Has a stay at Lot 7 ended?')
        ->assertSeeInHtml('was expected to end on')->assertDontSeeInHtml('{&quot;');
});
