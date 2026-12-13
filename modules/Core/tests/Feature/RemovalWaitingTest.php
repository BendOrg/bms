<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\Removals;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
});

/**
 * A lot owner whose removal is confirmed: still on the roll, so the request waits. Another owner of the
 * lot receives its invoices.
 *
 * @return array{0: Contact, 1: RemovalRequest, 2: Lot}
 */
function rwWaiting(): array
{
    $person = Contact::factory()->create(['first_name' => 'Wilhelmina', 'last_name' => 'Quuxton', 'phone' => '02 5550 9876']);
    $lot = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2015-01-01', 'receives_invoice' => true]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2015-01-01', 'receives_invoice' => false]);
    $removals = app(Removals::class);
    $request = $removals->ask($person, $person, 'on_page');
    $removals->prepare($request, Contact::factory()->inGroup('admin-team')->create());
    $confirmer = Contact::factory()->inGroup('admin-team')->create();
    test()->actingAs($confirmer);
    $removals->confirm($request, $confirmer);
    expect($request->fresh()->status)->toBe('waiting');

    return [$person->fresh(), $request->fresh(), $lot];
}

it('gives a waiting person no log-in again', function () {
    [$person] = rwWaiting();

    $this->actingAs(Contact::factory()->systemAdmin()->create())
        ->post("/contacts/{$person->id}/login", ['login' => 'user'])
        ->assertStatus(422)->assertSee('being removed');

    expect($person->fresh()->login)->toBe(LoginKind::None);
});

it('takes no details back in for a waiting person', function () {
    [$person] = rwWaiting();
    $admin = Contact::factory()->systemAdmin()->create();

    $this->actingAs($admin)->get("/contacts/{$person->id}/edit")->assertStatus(422);
    $this->actingAs($admin)->patch("/contacts/{$person->id}/edit", [
        'first_name' => 'Wilhelmina', 'last_name' => 'Quuxton', 'phone' => '02 5550 9876', 'notes' => 'Back again',
    ])->assertStatus(422);

    $person->refresh();
    expect($person->phone)->toBeNull()->and($person->notes)->toBeNull();
});

it('gives a waiting person no new carer', function () {
    [$person] = rwWaiting();
    $carer = Contact::factory()->create();

    $this->actingAs(Contact::factory()->systemAdmin()->create())
        ->post("/contacts/{$person->id}/carers", ['carer_contact_id' => $carer->id, 'from' => '2027-01-01'])
        ->assertStatus(422);

    expect(CarerLink::query()->where('contact_id', $person->id)->count())->toBe(0);
});

it('puts a waiting person in no access group', function () {
    [$person] = rwWaiting();
    // Even if a log-in came back some other way, the group pages do not offer or take them.
    DB::table('contacts')->where('id', $person->id)->update(['login' => LoginKind::User->value, 'active' => true]);
    $admin = Contact::factory()->systemAdmin()->create();
    $group = AccessGroup::query()->where('key', 'residents')->firstOrFail();

    $this->actingAs($admin)->get("/access-groups/{$group->key}")->assertOk()->assertDontSee('Quuxton');
    $this->actingAs($admin)->post("/access-groups/{$group->key}/members", ['contact_id' => $person->id])
        ->assertSessionHasErrors('contact_id');

    expect(AccessGroupMember::query()->current()->where('contact_id', $person->id)->count())->toBe(0);
});

it('moves no invoice tick to a waiting owner', function () {
    [$person, , $lot] = rwWaiting();
    $theirs = LotOwner::query()->where('contact_id', $person->id)->sole();

    $this->actingAs(Contact::factory()->systemAdmin()->create())
        ->post("/register/lots/{$lot->id}/owners/{$theirs->id}/receives-invoice")
        ->assertStatus(422);

    expect($theirs->fresh()->receives_invoice)->toBeFalse();
});

it('wipes again what may have come back before it finishes', function () {
    [$person, $request] = rwWaiting();
    // Made-up stale data, as if a path had let it back in while the request waited.
    $person->phone = '02 5550 1111';
    $person->mobile = '0400 111 222';
    $person->notes = 'Typed back in';
    $person->login = LoginKind::User;
    $person->save();
    DB::table('sessions')->insert(['id' => 'made-up-session', 'user_id' => $person->id, 'ip_address' => '203.0.113.77', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
    DB::table('password_reset_tokens')->insert(['email' => $person->email, 'token' => 'made-up', 'created_at' => now()]);

    app(Removals::class)->finishRest($request);

    $person->refresh();
    expect($person->isRemoved())->toBeTrue()
        ->and($person->phone)->toBeNull()->and($person->mobile)->toBeNull()
        ->and($person->notes)->toBeNull()
        ->and($person->login)->toBe(LoginKind::None)
        ->and(DB::table('sessions')->where('user_id', $person->id)->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);
});

it('keeps the address for service of a waiting owner and wipes it when the removal finishes', function () {
    [$person, $request] = rwWaiting();
    $person->address = 'Made-up Street 1';
    $person->address_for_service = 'PO Box 12, Bellingen NSW 2454';
    $person->save();
    expect($person->fresh()->address_for_service)->toBe('PO Box 12, Bellingen NSW 2454')
        ->and(DB::table('audit_personal')->where('contact_id', $person->id)->where('slot', 'like', '%address_for_service')->whereNotNull('value')->count())->toBeGreaterThan(0);

    app(Removals::class)->finishRest($request);

    expect($person->fresh()->address_for_service)->toBeNull()->and($person->fresh()->address)->toBeNull()
        ->and(DB::table('audit_personal')->where('contact_id', $person->id)->where('slot', 'like', '%address_for_service')->whereNotNull('value')->count())->toBe(0);
});
