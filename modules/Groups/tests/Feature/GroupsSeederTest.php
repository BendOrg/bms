<?php

use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
use Modules\Groups\Models\GroupRole;
use Modules\Groups\Roles\Role;
use Modules\Groups\Seeders\GroupsSeeder;

beforeEach(function () {
    config(['bms.seed_password' => 'made-up-seed-pass']);
    $this->seed(CoreSeeder::class);
});

it('seeds the made-up tree with every arrangement the design names', function () {
    Mail::fake();
    $this->seed(GroupsSeeder::class);

    $groups = app(Groups::class);
    $byLabel = $groups->current()->keyBy(fn (Group $g) => $g->label());
    $cc = Group::query()->where('kind', 'committee')->sole();
    $today = BendDate::today();

    expect(GroupRole::currentOn($today)->where('group_id', $cc->id)->where('role', 'treasurer')->count())->toBe(1)
        ->and(GroupRole::currentOn($today)->where('group_id', $cc->id)->whereIn('role', ['facilitator', 'secretary', 'treasurer'])->distinct()->count('role'))->toBe(3)
        ->and($byLabel->keys()->all())->toContain('Land', 'Social', 'Built Environment', 'Social › Neighbourhood House', 'Built Environment › Technical', 'Built Environment › Greywater', 'Built Environment › Fire systems', 'Built Environment › Care of Ground', 'Coordination Committee › Finance Team', 'Coordination Committee › Energy Resilience')
        ->and($groups->convenorIds($byLabel['Built Environment']))->toBe([])
        ->and(GroupRole::currentOn($today)->where('represents_group_id', $byLabel['Built Environment']->id)->exists())->toBeFalse()
        ->and(GroupRole::currentOn($today)->where('represents_group_id', $byLabel['Built Environment › Technical']->id)->exists())->toBeTrue()
        ->and(GroupRole::currentOn($today)->where('role', Role::Representative->value)->whereNotNull('represents_contact_id')->exists())->toBeTrue()
        ->and(GroupMembership::where('state', 'requested')->exists())->toBeFalse();

    $greywater = $groups->convenorIds($byLabel['Built Environment › Greywater']);
    expect($greywater)->toHaveCount(1)
        ->and(GroupRole::currentOn($today)->where('represents_group_id', $byLabel['Social']->id)->pluck('contact_id')->all())->toBe($greywater);
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('seeds only made-up people and no organisation with a log-in', function () {
    $this->seed(GroupsSeeder::class);

    expect(GroupMembership::query()->with('contact')->get()->every(fn (GroupMembership $m) => str_ends_with((string) $m->contact->email, '@example.test')))->toBeTrue()
        ->and(Contact::query()->whereNotNull('organisation_name')->where('login', '!=', 'none')->exists())->toBeFalse();
});

it('shows the tree and the committee with three seats filled to the seeded Finance Team log-in', function () {
    $this->seed(GroupsSeeder::class);
    $treasurer = Contact::where('email', 'finance-team@example.test')->firstOrFail();
    $cc = Group::query()->where('kind', 'committee')->sole();

    $this->actingAs($treasurer)->get('/groups')->assertOk()->assertSee('Built Environment')->assertSee('Energy Resilience');
    $this->actingAs($treasurer)->get(route('groups.show', $cc, false))->assertOk()->assertSee('Facilitator')->assertSee('Secretary')->assertSee('Treasurer')->assertSee('Made-up Housing Association');
});

it('runs twice without adding the groups again', function () {
    $this->seed(GroupsSeeder::class);
    $counts = [Group::count(), GroupMembership::count(), GroupRole::count()];

    $this->seed(GroupsSeeder::class);

    expect([Group::count(), GroupMembership::count(), GroupRole::count()])->toBe($counts);
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new GroupsSeeder)->run())->toThrow(RuntimeException::class, 'production');
    expect(Group::count())->toBe(0);
});
