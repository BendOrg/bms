<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Core\Access\Access;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Modules\ModuleRegistry;

beforeEach(fn () => StarterGroups::ensureAll());

it('shows the list with member counts to whoever may see access groups', function (string $group) {
    $viewer = Contact::factory()->inGroup($group)->create();
    Contact::factory()->count(2)->inGroup('auditors')->create();

    $this->actingAs($viewer)->get('/access-groups')->assertOk()
        ->assertSee('Access groups')->assertSee('Finance Team')->assertSee('Auditors')
        ->assertSeeInOrder(['Auditors', $group === 'auditors' ? '3 members' : '2 members']);
})->with(['finance-team', 'admin-team', 'bookkeepers', 'auditors']);

it('forbids the access group pages to anyone without the ability', function (string $group) {
    $this->actingAs(Contact::factory()->inGroup($group)->create());
    $residents = StarterGroups::ensure('residents');

    $this->get('/access-groups')->assertForbidden();
    $this->get("/access-groups/{$residents->key}")->assertForbidden();
})->with(['residents', 'convenors', 'house-sitters']);

it('lists a group\'s abilities by module, with reads or changes, and no object rules', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());
    $group = StarterGroups::ensure('finance-team');

    $this->get("/access-groups/{$group->key}")->assertOk()
        ->assertSee('Finance Team')
        ->assertSeeInOrder(['Core', 'See the audit trail', 'reads', 'Switch modules on and off', 'changes'])
        ->assertSee('Register')->assertSee('Work hours')
        ->assertDontSee('see-person')->assertDontSee('withdraw-entry')
        // Auditors read: no tick, untick or group controls.
        ->assertDontSee('Untick')->assertDontSee('>Tick<', false)->assertDontSee('Withdraw this group')->assertDontSee('New access group');
});

it('marks an ability of a switched-off module', function () {
    app(ModuleRegistry::class)->switchTo('workhours', false, 'Testing');
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $this->get('/access-groups/finance-team')->assertOk()->assertSee('(module switched off)');
});

it('lets a system admin create, rename and withdraw a group', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin)->get('/access-groups')->assertSee('New access group');

    $this->post('/access-groups', ['key' => 'garden-team', 'name' => 'Garden Team', 'description' => 'Looks after the garden'])
        ->assertRedirect('/access-groups/garden-team');
    $group = AccessGroup::query()->where('key', 'garden-team')->sole();
    expect($group->name)->toBe('Garden Team');

    $this->patch('/access-groups/garden-team', ['name' => 'Gardeners', 'description' => 'The garden'])->assertRedirect('/access-groups/garden-team');
    expect($group->fresh()->name)->toBe('Gardeners')->and($group->fresh()->description)->toBe('The garden');
    $entry = AuditEntry::query()->where('subject_type', AccessGroup::class)->where('action', 'update')->sole();
    expect($entry->before_values)->toMatchArray(['name' => 'Garden Team'])->and($entry->after_values)->toMatchArray(['name' => 'Gardeners']);

    $this->post('/access-groups/garden-team/withdraw', ['reason' => ' '])->assertSessionHasErrors('reason');
    $this->post('/access-groups/garden-team/withdraw', ['reason' => 'Merged into Admin Team'])->assertRedirect('/access-groups');
    expect($group->fresh()->withdrawn_at)->not->toBeNull()->and($group->fresh()->withdrawal_reason)->toBe('Merged into Admin Team');
});

it('refuses a key that is taken, even by a withdrawn group, or not in the form of a key', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $old = AccessGroup::factory()->create(['key' => 'old-team']);
    $old->withdraw('Gone');
    $before = AccessGroup::query()->count();

    $this->post('/access-groups', ['key' => 'old-team', 'name' => 'Old', 'description' => ''])->assertSessionHasErrors('key');
    $this->post('/access-groups', ['key' => 'Garden Team', 'name' => 'Garden', 'description' => ''])->assertSessionHasErrors('key');
    $this->post('/access-groups', ['key' => 'none', 'name' => 'None', 'description' => ''])->assertSessionHasErrors('key');
    expect(AccessGroup::query()->count())->toBe($before);
});

it('lets only a system admin create, rename, withdraw, tick and untick', function (string $group) {
    $this->actingAs(Contact::factory()->inGroup($group)->create());
    $target = StarterGroups::ensure('residents');
    $ticks = $target->abilities()->count();

    $this->post('/access-groups', ['key' => 'garden-team', 'name' => 'Garden Team', 'description' => ''])->assertForbidden();
    $this->patch('/access-groups/residents', ['name' => 'Everyone', 'description' => ''])->assertForbidden();
    $this->post('/access-groups/residents/withdraw', ['reason' => 'x'])->assertForbidden();
    $this->post('/access-groups/residents/tick', ['ability' => 'edit-register'])->assertForbidden();
    $this->post('/access-groups/residents/untick', ['ability' => 'use-board', 'reason' => 'x'])->assertForbidden();

    expect(AccessGroup::query()->where('key', 'garden-team')->exists())->toBeFalse()
        ->and($target->fresh()->name)->toBe('Residents')->and($target->fresh()->withdrawn_at)->toBeNull()
        ->and($target->abilities()->count())->toBe($ticks);
})->with(['finance-team', 'admin-team', 'auditors']);

it('lets a system admin tick without a reason and untick with one, both audited', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $resident = Contact::factory()->inGroup('residents')->create();
    $this->actingAs($admin);

    $this->post('/access-groups/residents/tick', ['ability' => 'view-audit'])->assertRedirect('/access-groups/residents#ability-view-audit');
    expect(app(Access::class)->abilitiesOf($resident))->toContain('view-audit');
    expect(AuditEntry::query()->where('subject_type', AccessGroupAbility::class)->latest('id')->first()->text())
        ->toBe("Residents was given 'See the audit trail' by {$admin->name}.");

    $this->post('/access-groups/residents/untick', ['ability' => 'view-audit', 'reason' => ''])->assertSessionHasErrors('reason');
    $this->post('/access-groups/residents/untick', ['ability' => 'view-audit', 'reason' => 'Not for everyone'])->assertRedirect('/access-groups/residents#ability-view-audit');
    expect(app(Access::class)->abilitiesOf($resident))->not->toContain('view-audit');
});

it('refuses to tick an object rule or an unknown ability', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $this->post('/access-groups/residents/tick', ['ability' => 'see-person'])->assertSessionHasErrors('ability');
    $this->post('/access-groups/residents/tick', ['ability' => 'no-such-thing'])->assertSessionHasErrors('ability');
});

it('lets whoever manages group members add and remove members of any group', function (string $group) {
    $actor = Contact::factory()->inGroup($group)->create();
    $person = Contact::factory()->inNoGroup()->create();
    $this->actingAs($actor);

    $this->get('/access-groups/auditors')->assertOk()->assertSee('Add a member');
    $this->post('/access-groups/auditors/members', ['contact_id' => $person->id])->assertRedirect('/access-groups/auditors#members');
    expect(app(Access::class)->abilitiesOf($person))->toContain('view-audit');
    $this->get('/access-groups/auditors')->assertSee($person->name);

    $this->post('/access-groups/auditors/members/remove', ['contact_id' => $person->id, 'reason' => ''])->assertSessionHasErrors('reason');
    $this->post('/access-groups/auditors/members/remove', ['contact_id' => $person->id, 'reason' => 'Audit is done'])->assertRedirect('/access-groups/auditors#members');
    expect(app(Access::class)->abilitiesOf($person))->toBe([]);
    expect(AccessGroupMember::query()->where('contact_id', $person->id)->sole()->withdrawal_reason)->toBe('Audit is done');
})->with(['finance-team', 'admin-team']);

it('forbids adding and removing members to whoever may not manage them', function (string $group) {
    $this->actingAs(Contact::factory()->inGroup($group)->create());
    $person = Contact::factory()->inGroup('residents')->create();

    $this->get('/access-groups/residents')->assertDontSee('Add a member');
    $this->post('/access-groups/auditors/members', ['contact_id' => $person->id])->assertForbidden();
    $this->post('/access-groups/residents/members/remove', ['contact_id' => $person->id, 'reason' => 'x'])->assertForbidden();
    expect(app(Access::class)->abilitiesOf($person))->not->toContain('view-audit')->toContain('use-board');
})->with(['bookkeepers', 'auditors']);

it('lets nobody add or remove themselves, a system admin included', function (string $state) {
    $actor = $state === 'systemAdmin' ? Contact::factory()->systemAdmin()->create() : Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($actor);

    $this->post('/access-groups/finance-team/members', ['contact_id' => $actor->id])
        ->assertForbidden()->assertSee('You cannot change your own access groups.');
    if ($state !== 'systemAdmin') {
        $this->post('/access-groups/admin-team/members/remove', ['contact_id' => $actor->id, 'reason' => 'x'])
            ->assertForbidden()->assertSee('You cannot change your own access groups.');
    }
    expect(StarterGroups::ensure('finance-team')->members()->where('contact_id', $actor->id)->exists())->toBeFalse();
})->with(['systemAdmin', 'admin-team']);

it('offers only switched-on log-ins as new members', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    Contact::factory()->inNoGroup()->create(['first_name' => 'Onna', 'last_name' => 'Madeup']);
    Contact::factory()->inNoGroup()->create(['first_name' => 'Offra', 'last_name' => 'Madeup', 'active' => false]);

    $this->get('/access-groups/auditors')->assertOk()->assertSee('Madeup, Onna')->assertDontSee('Offra');
});

it('adds only people who have a log-in, and changes nothing in a withdrawn group', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $none = Contact::factory()->withoutLogin()->create();
    $leaving = Contact::factory()->leavingUser()->create();
    $person = Contact::factory()->inNoGroup()->create();
    $old = AccessGroup::factory()->create(['key' => 'old-team']);
    $old->withdraw('Gone');

    $this->post('/access-groups/residents/members', ['contact_id' => $none->id])->assertSessionHasErrors('contact_id');
    $this->post('/access-groups/residents/members', ['contact_id' => $leaving->id])->assertSessionHasErrors('contact_id');
    $this->post('/access-groups/old-team/members', ['contact_id' => $person->id])->assertStatus(422);
    $this->post('/access-groups/old-team/tick', ['ability' => 'view-audit'])->assertStatus(422);
    $this->get('/access-groups/old-team')->assertOk()->assertSee('Withdrawn')->assertSee('Gone');
});

it('warns system admins on every Admin page while there is only one system admin', function (string $page) {
    $warning = 'BMS has only one system admin. Make a second one so that nobody is locked out.';
    $admin = Contact::factory()->systemAdmin()->create();
    Contact::factory()->systemAdmin()->create(['active' => false]);

    $this->actingAs($admin)->get($page)->assertOk()->assertSee($warning);
    $this->get('/me')->assertDontSee($warning);
    // Finance Team holds every Admin page too, but is no system admin.
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get($page)->assertOk()->assertDontSee($warning);

    Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin)->get($page)->assertOk()->assertDontSee($warning);
})->with(['/policies', '/audit', '/modules', '/ip-blocks', '/access-groups', '/access-groups/residents']);

it('puts Access groups in the Admin menu for whoever may see them', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/me')->assertSee('href="/access-groups"', false);
    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/me')->assertDontSee('href="/access-groups"', false);
});

it('shows a group page with every section folded and Members first', function () {
    $admin = Contact::factory()->inNoGroup()->create(['login' => LoginKind::SystemAdmin]);
    Contact::factory()->inGroup('residents')->create();

    $html = $this->actingAs($admin)->get('/access-groups/residents')->assertOk()
        ->assertSee('Open all')
        ->assertSeeInOrder(['id="members"', '1 member', 'What the group may do', 'id="module-core"'], false)
        ->getContent();

    expect(substr_count($html, '<details data-section'))->toBeGreaterThanOrEqual(5)
        ->and($html)->not->toContain('<details data-section open');
});

it('loads a group that still holds the retired birth-date ability and does not list it', function () {
    $this->actingAs($viewer = Contact::factory()->inGroup('auditors')->create());
    $group = StarterGroups::ensure('finance-team');
    AccessGroupAbility::query()->forceCreate(['access_group_id' => $group->id, 'ability' => 'view-birthdates']);
    app(Access::class)->forget();

    $this->get("/access-groups/{$group->key}")->assertOk()->assertDontSee('See birth dates')->assertDontSee('view-birthdates');
    expect(Gate::allows('view-birthdates'))->toBeFalse();
});

it('shows the lock after each ability that needs two-step log-in and not after self-service ones', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $html = $this->get('/access-groups/residents')->assertOk()->getContent();
    $li = fn (string $key) => (string) str($html)->after('id="ability-'.$key.'"')->before('</li>');

    expect($li('view-contacts'))->toContain('Needs two-step log-in')
        ->and($li('edit-my-details'))->not->toContain('Needs two-step log-in');
});

it('says why members must use two-step log-in', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $this->get('/access-groups/auditors')->assertOk()
        ->assertSee('Members must use two-step log-in because of:')
        ->assertSee('See the audit trail');
});

it('says nothing about two-step log-in for a group of self-service abilities', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $this->get('/access-groups/residents')->assertOk()->assertDontSee('Members must use two-step log-in');
});

it('puts the lock after the name of each group whose members must use two-step log-in', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());

    $html = $this->get('/access-groups')->assertOk()->getContent();
    $card = function (string $key) use ($html): string {
        $start = strpos($html, 'id="group-'.$key.'"');
        expect($start)->not->toBeFalse();

        return substr($html, $start, strpos($html, '</h2>', $start) - $start);
    };

    expect($card('auditors'))->toContain('Members must use two-step log-in')
        ->and($card('finance-team'))->toContain('Members must use two-step log-in')
        ->and($card('residents'))->not->toContain('Members must use two-step log-in')
        ->and($card('house-sitters'))->not->toContain('Members must use two-step log-in');
});

it('puts the lock after the name of each member who uses two-step log-in', function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());
    $on = Contact::factory()->inGroup('bookkeepers')->create();
    TwoStepLogin::forceCreate(['contact_id' => $on->id, 'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'confirmed_at' => now()]);
    $off = Contact::factory()->inGroup('bookkeepers')->create();

    $html = $this->get('/access-groups/bookkeepers')->assertOk()->getContent();
    $row = function (Contact $c) use ($html): string {
        $start = strpos($html, 'href="/contacts/'.$c->id.'"');
        expect($start)->not->toBeFalse();

        return substr($html, $start, strpos($html, '</td>', $start) - $start);
    };

    expect($row($on))->toContain('Uses two-step log-in')
        ->and($row($off))->not->toContain('Uses two-step log-in');
});

it('asks the reason for removing a member or taking an ability away in a pop-up, and reopens it when refused', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    $member = Contact::factory()->inGroup('auditors')->create();

    $html = $this->get('/access-groups/auditors')->assertOk()->getContent();
    $remove = "remove-member-{$member->id}";
    expect($html)->toContain("data-dialog-open=\"{$remove}\"")
        ->and(preg_replace('#<dialog.*?</dialog>#s', '', $html))->not->toContain('name="reason"')
        ->and(Str::between($html, "<dialog id=\"{$remove}\"", '</dialog>'))->toContain('name="reason"')
        ->and($html)->toContain('data-dialog-open="untick-view-audit"')
        ->and(Str::between($html, '<dialog id="untick-view-audit"', '</dialog>'))->toContain('name="reason"');

    $this->followingRedirects()->from('/access-groups/auditors')
        ->post('/access-groups/auditors/members/remove', ['contact_id' => $member->id, 'reason' => '', 'dialog' => $remove])
        ->assertOk()->assertSee("<dialog id=\"{$remove}\" data-open-on-load", false);
    $this->followingRedirects()->from('/access-groups/auditors')
        ->post('/access-groups/auditors/untick', ['ability' => 'view-audit', 'reason' => '', 'dialog' => 'untick-view-audit'])
        ->assertOk()->assertSee('<dialog id="untick-view-audit" data-open-on-load', false);
});

it('keeps the access group forms behind buttons and opens one again when a save is refused', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin);

    $html = $this->get('/access-groups')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="new-group"')
        ->and(Str::before($html, '<dialog id="new-group"'))->not->toContain('name="key"');
    $this->followingRedirects()->from('/access-groups')->post('/access-groups', ['key' => '', 'name' => '', 'dialog' => 'new-group'])
        ->assertOk()->assertSee('<dialog id="new-group" data-open-on-load', false);

    $page = '/access-groups/auditors';
    $html = $this->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="add-member"')->toContain('data-dialog-open="rename-group"')->toContain('data-dialog-open="withdraw-group"')
        ->and(preg_replace('#<dialog.*?</dialog>#s', '', $html))->not->toContain('name="contact_id"')->not->toContain('name="description"')->not->toContain('name="reason"');
    $this->followingRedirects()->from($page)->post($page.'/withdraw', ['reason' => '', 'dialog' => 'withdraw-group'])
        ->assertOk()->assertSee('<dialog id="withdraw-group" data-open-on-load', false);
    $this->followingRedirects()->from($page)->patch($page, ['name' => '', 'dialog' => 'rename-group'])
        ->assertOk()->assertSee('<dialog id="rename-group" data-open-on-load', false);
    $this->followingRedirects()->from($page)->post($page.'/members', ['contact_id' => '', 'dialog' => 'add-member'])
        ->assertOk()->assertSee('<dialog id="add-member" data-open-on-load', false);
});
