<?php

use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\TwoStep\TwoStepRule;

it('marks exactly the self-service abilities', function () {
    $keys = collect(app(AbilityRegistry::class)->all())->filter(fn ($a) => $a->selfService)->map(fn ($a) => $a->key)->values()->all();

    expect($keys)->toEqualCanonicalizing(['edit-my-details', 'manage-own-tenancies', 'record-own-move-out', 'record-own-hours', 'add-task', 'use-board', 'manage-wh-member-tasks', 'view-wh-reports', 'view-groups', 'manage-convened-group-members']);
});

it('needs two-step for every starter officer group', function (string $key) {
    expect(app(TwoStepRule::class)->needs(Contact::factory()->inGroup($key)->create()))->toBeTrue();
})->with(['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'auditors']);

it('does not need two-step for residents or house-sitters', function (string $key) {
    expect(app(TwoStepRule::class)->needs(Contact::factory()->inNoGroup()->inGroup($key)->create()))->toBeFalse();
})->with(['residents', 'house-sitters']);

it('needs two-step for a system admin in no group', function () {
    $admin = Contact::factory()->inNoGroup()->create(['login' => LoginKind::SystemAdmin]);

    expect(app(TwoStepRule::class)->needs($admin))->toBeTrue();
});

it('ignores abilities of a switched-off module', function () {
    $group = AccessGroup::factory()->create(['name' => 'Period viewers']);
    $group->tick('view-wh-periods', null);
    $member = Contact::factory()->inNoGroup()->create();
    $group->addMember($member, $member);

    expect(app(TwoStepRule::class)->needs($member))->toBeTrue();

    app(ModuleRegistry::class)->switchTo('workhours', false, 'test');

    $rule = app(TwoStepRule::class);
    expect($rule->needs($member))->toBeFalse()->and($rule->reasons($member))->toBe([]);
});

it('ignores a leaving user\'s abilities', function () {
    $leaver = Contact::factory()->inGroup('finance-team')->create(['login' => LoginKind::LeavingUser]);

    expect(app(TwoStepRule::class)->needs($leaver))->toBeFalse()->and(app(TwoStepRule::class)->reasons($leaver))->toBe([]);
});

it('lists the reasons as ability definitions', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $keys = array_map(fn ($a) => $a->key, app(TwoStepRule::class)->reasons($auditor));

    expect($keys)->toContain('view-audit')
        ->and(array_intersect($keys, ['edit-my-details', 'manage-own-tenancies', 'record-own-move-out', 'record-own-hours', 'add-task', 'use-board', 'manage-wh-member-tasks', 'view-wh-reports', 'view-groups', 'manage-convened-group-members']))->toBe([]);
});

it('lists a group\'s reasons', function () {
    $group = AccessGroup::factory()->create(['name' => 'X']);
    $group->tick('view-audit', null);
    $group->tick('record-own-hours', null);

    expect(array_map(fn ($a) => $a->key, app(TwoStepRule::class)->forGroup($group)))->toBe(['view-audit']);
});

it('reads ticks, membership and module state fresh on the same instance', function () {
    $rule = app(TwoStepRule::class);
    $group = AccessGroup::factory()->create(['name' => 'Fresh']);
    $person = Contact::factory()->inNoGroup()->create();

    expect($rule->needs($person))->toBeFalse();

    $group->addMember($person, $person);
    $group->tick('view-audit', null);
    expect($rule->needs($person))->toBeTrue();

    $group->untick('view-audit', $person, 'test');
    expect($rule->needs($person))->toBeFalse();

    $group->tick('view-wh-periods', null);
    expect($rule->needs($person))->toBeTrue();

    app(ModuleRegistry::class)->switchTo('workhours', false, 'test');
    expect($rule->needs($person))->toBeFalse();
});
