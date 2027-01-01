<?php

use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

// A system admin views BMS as a member of one access group, and switches back (#469).

function vaAdmin(): Contact
{
    return Contact::factory()->systemAdmin()->create(['first_name' => 'Sol', 'last_name' => 'Admin', 'details_confirmed_at' => now()]);
}

it('gives a system admin exactly the ticks of the group they view as, and everything again afterwards', function (string $key) {
    // The group exists, with its starter ticks, and has a member to compare with.
    $member = Contact::factory()->inGroup($key)->create(['details_confirmed_at' => now()]);
    $abilities = collect(app(AbilityRegistry::class)->all())->reject(fn ($definition) => $definition->objectRule)->pluck('key');
    $may = fn (Contact $who) => $abilities->filter(fn (string $ability) => Gate::forUser($who)->allows($ability))->values()->all();
    $admin = vaAdmin();
    $this->actingAs($admin);
    $everything = $may($admin);

    $this->post('/me/view-as', ['access_group' => $key])->assertRedirect('/');
    $this->get('/')->assertOk()->assertSeeText('You\'re viewing BMS as '.AccessGroup::query()->where('key', $key)->sole()->name);
    expect($may($admin))->toBe($may($member))->not->toBe($everything)
        ->and($admin->actsAsSystemAdmin())->toBeFalse()
        // What the log-in is has not changed.
        ->and($admin->isSystemAdmin())->toBeTrue()
        ->and($admin->fresh()->accessGroups)->toHaveCount(0);

    $this->post('/me/view-as/stop');
    $this->get('/')->assertOk()->assertDontSeeText('You\'re viewing BMS as')->assertSeeText('System admin');
    expect($may($admin))->toBe($everything)->and($admin->actsAsSystemAdmin())->toBeTrue();
})->with(['residents', 'finance-team', 'auditors']);

it('refuses what only a system admin may do while they view as a group that could reach the page', function () {
    $other = Contact::factory()->inGroup('admin-team')->create(['details_confirmed_at' => now()]);
    $this->actingAs(vaAdmin());
    $tick = ['ability' => 'view-audit', 'reason' => 'Made-up'];

    $this->post('/me/view-as', ['access_group' => 'admin-team']);
    $this->post('/access-groups/admin-team/untick', $tick)->assertForbidden();
    $this->post('/access-groups', ['key' => 'made-up', 'name' => 'Made up'])->assertForbidden();
    $this->post("/contacts/{$other->id}/login", ['login' => 'system_admin'])->assertForbidden();
    $this->get('/styleguide')->assertForbidden();
    expect($other->fresh()->isSystemAdmin())->toBeFalse();

    $this->post('/me/view-as/stop');
    $this->get('/styleguide')->assertOk();
});

it('offers the way back on a page the group cannot open, and returns to that page', function () {
    Contact::factory()->inGroup('residents')->create();
    $this->actingAs(vaAdmin())->post('/me/view-as', ['access_group' => 'residents']);

    $this->get('/access-groups')->assertForbidden()->assertSeeText('and that group cannot open this page')->assertSee('action="/me/view-as/stop"', false);
    $this->from('/access-groups')->post('/me/view-as/stop')->assertRedirect('/access-groups');
    $this->get('/access-groups')->assertOk();
});

it('moves straight from one group to another, and ends when the group is withdrawn', function () {
    Contact::factory()->inGroup('residents')->create();
    Contact::factory()->inGroup('auditors')->create();
    $this->actingAs($admin = vaAdmin());

    $this->post('/me/view-as', ['access_group' => 'residents']);
    $this->post('/me/view-as', ['access_group' => 'auditors'])->assertRedirect('/');
    $auditors = AccessGroup::query()->where('key', 'auditors')->sole();
    $this->get('/')->assertSeeText("You're viewing BMS as {$auditors->name}");

    $auditors->withdraw('Made-up');
    $this->get('/')->assertDontSeeText('You\'re viewing BMS as');
    expect($admin->actsAsSystemAdmin())->toBeTrue();
});

it('is for system admins only, and never works for anyone else who has the choice in their session', function () {
    $member = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($member);

    $this->get('/')->assertDontSee('data-dialog-open="view-as"', false);
    $this->post('/me/view-as', ['access_group' => 'finance-team'])->assertForbidden();
    $this->post('/me/view-as/stop')->assertForbidden();

    $finance = AccessGroup::query()->where('key', 'finance-team')->sole();
    $this->withSession(['core.viewing_as' => ['id' => $finance->id, 'name' => $finance->name]])->get('/access-groups')->assertForbidden();
    $this->get('/')->assertDontSeeText('You\'re viewing BMS as');
});

it('refuses a group that does not exist or is withdrawn', function () {
    Contact::factory()->inGroup('auditors')->create();
    AccessGroup::query()->where('key', 'auditors')->sole()->withdraw('Made-up');
    $this->actingAs(vaAdmin());

    foreach (['', 'nobody', 'auditors'] as $key) {
        $this->post('/me/view-as', ['access_group' => $key])->assertSessionHasErrors('access_group');
    }
    $this->get('/')->assertDontSeeText('You\'re viewing BMS as');
});

it('keeps both steps in the audit trail, and what is saved meanwhile under the system admin\'s own name', function () {
    Contact::factory()->inGroup('residents')->create();
    $this->actingAs($admin = vaAdmin());

    $this->post('/me/view-as', ['access_group' => 'residents']);
    $this->post('/me/view-as/stop');
    // Pressed twice, it writes nothing more.
    $this->post('/me/view-as/stop');

    expect(AuditEntry::query()->whereIn('action', ['view_as_start', 'view_as_stop'])->orderBy('id')->get()->map(fn ($e) => [$e->action, $e->user_id])->all())
        ->toBe([['view_as_start', $admin->id], ['view_as_stop', $admin->id]]);
});

it('ends at log-out', function () {
    Contact::factory()->inGroup('residents')->create();
    $this->actingAs(vaAdmin())->post('/me/view-as', ['access_group' => 'residents'])->assertSessionHas('core.viewing_as');

    $this->post('/logout')->assertSessionMissing('core.viewing_as');
});
